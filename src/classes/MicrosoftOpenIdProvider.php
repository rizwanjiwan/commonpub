<?php

namespace rizwanjiwan\common\classes;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Monolog\Logger;
use rizwanjiwan\common\interfaces\SsoProvider;
use rizwanjiwan\common\classes\exceptions\AuthorizationException;
use rizwanjiwan\common\classes\exceptions\RejectedAuthorizationCodeException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Microsoft\Graph\GraphServiceClient;
use Microsoft\Graph\GraphRequestAdapter;
use Microsoft\Graph\Core\GraphClientFactory;
use Microsoft\Graph\Core\Middleware\GraphRetryHandler;
use Microsoft\Graph\Generated\Users\Item\UserItemRequestBuilderGetRequestConfiguration;
use Microsoft\Graph\Generated\Users\Item\UserItemRequestBuilderGetQueryParameters;
use Microsoft\Kiota\Abstractions\Authentication\AccessTokenProvider;
use Microsoft\Kiota\Abstractions\Authentication\AllowedHostsValidator;
use Microsoft\Kiota\Abstractions\Authentication\BaseBearerTokenAuthenticationProvider;
use Http\Promise\Promise;
use Http\Promise\FulfilledPromise;
use stdClass;
use Throwable;

/** Microsoft OIDC authentication, trusted customer organizations and personal-email diagnostics. */
class MicrosoftOpenIdProvider extends GenericProvider implements SsoProvider
{
    public const PERSONAL_TENANT_ID = '9188040d-6c67-4c5b-b112-36a304b66dad';
    private const DISCOVERY_URL = 'https://login.microsoftonline.com/common/v2.0/.well-known/openid-configuration';
    private const KEYS_URL = 'https://login.microsoftonline.com/common/discovery/v2.0/keys';
    private const ISSUER_TEMPLATE = 'https://login.microsoftonline.com/{tenantid}/v2.0';
    private const MAX_TOKEN_LENGTH = 32768;
    private const HTTP_TIMEOUT_SECONDS = 2;
    private const METADATA_CACHE_SECONDS = 300;

    private Logger $log;
    private ?stdClass $validatedClaims = null;
    /** @var array<string, stdClass> Fixed-host public metadata cached within this provider. */
    private array $metadataDocuments = [];
    /** @var array<string, int> Fetch times prevent indefinite reuse in long-lived provider instances. */
    private array $metadataFetchedAt = [];

    /**
     * Validate Microsoft signature, issuer, audience, time and browser binding.
     *
     * Decoded candidates stay unverified in logs until every check passes.
     * authenticate() requires the resulting private validated claims before it
     * considers work-account or personal-account policy. Graph tokens stay opaque.
     *
     * @param AccessTokenInterface $token Real authorization-code token response.
     * @param PendingOAuthLogin|null $pending Consumed browser-bound login attempt.
     * @param SsoObservation $observation Safe validation status and identity evidence.
     * @return void Validation failure leaves private validatedClaims null and records its category.
     */
    public function observeIdToken(AccessTokenInterface $token, ?PendingOAuthLogin $pending, SsoObservation $observation): void
    {
        $this->validatedClaims = null;
        $observation->idTokenValidation = 'missing';
        try
        {
            $idToken = $token->getValues()['id_token'] ?? null;
            if ($idToken === null)
                return;
            $observation->idTokenValidation = 'malformed';
            if (!is_string($idToken) || strlen($idToken) > self::MAX_TOKEN_LENGTH)
                return;
            $parts = explode('.', $idToken);
            if (count($parts) !== 3)
                return;
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[0]));
            $claims = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[1]));
            if (!$header instanceof stdClass || !$claims instanceof stdClass)
                return;

            // Decode only for diagnostic candidates. None of these values is trusted yet.
            $observation->identifierSource = 'unverified_id_token';
            $observation->tenantId = SsoObservation::diagnosticString($claims->tid ?? null);
            $observation->objectId = SsoObservation::diagnosticString($claims->oid ?? null);
            $observation->subject = SsoObservation::diagnosticString($claims->sub ?? null);
            $observation->issuer = SsoObservation::diagnosticString($claims->iss ?? null);
            $observation->idTokenValidation = 'unsupported_algorithm';
            if (($header->alg ?? null) !== 'RS256')
                return;
            $observation->idTokenValidation = 'invalid_claims';
            if (!is_string($header->kid ?? null) || $header->kid === ''
                || !$this->isGuid($observation->tenantId) || !$this->isGuid($observation->objectId)
                || $observation->subject === null || ($claims->ver ?? null) !== '2.0'
                || !is_int($claims->exp ?? null) || !is_int($claims->iat ?? null)
                || !is_int($claims->nbf ?? null) || $claims->exp <= $claims->iat)
                return;

            $expectedIssuer = str_replace('{tenantid}', $observation->tenantId, self::ISSUER_TEMPLATE);
            $observation->idTokenValidation = 'issuer_mismatch';
            if ($observation->issuer !== $expectedIssuer)
                return;
            $observation->idTokenValidation = 'audience_mismatch';
            if (!is_string($this->clientId) || $this->clientId === '' || ($claims->aud ?? null) !== $this->clientId)
                return;

            $observation->idTokenValidation = 'key_fetch_failed';
            $discovery = $this->fetchDiagnosticJson(self::DISCOVERY_URL);
            if (($discovery->issuer ?? null) !== self::ISSUER_TEMPLATE
                || ($discovery->jwks_uri ?? null) !== self::KEYS_URL)
                return;
            $keySet = $this->fetchDiagnosticJson(self::KEYS_URL);
            $observation->idTokenValidation = 'key_not_found';
            $selectedKey = $this->findSigningKey($keySet, $header->kid);
            if ($selectedKey === null)
            {
                // A cached document may predate a signing-key rotation. Refresh the fixed URL once.
                unset($this->metadataDocuments[self::KEYS_URL]);
                $selectedKey = $this->findSigningKey($this->fetchDiagnosticJson(self::KEYS_URL), $header->kid);
            }
            if ($selectedKey === null)
                return;
            $observation->idTokenValidation = 'key_issuer_mismatch';
            if (!is_string($selectedKey->issuer ?? null)
                || str_replace('{tenantid}', $observation->tenantId, $selectedKey->issuer) !== $expectedIssuer)
                return;

            $observation->idTokenValidation = 'invalid_signature';
            // Pin the algorithm through the trusted RSA key, not an algorithm chosen by the JWT.
            $claims = JWT::decode($idToken, JWK::parseKeySet(['keys' => [(array)$selectedKey]], 'RS256'));
            $observation->idTokenValidation = 'not_yet_valid';
            if ($claims->iat > time())
                return;
            $observation->idTokenValidation = 'flow_unbound';
            if ($pending === null || $pending->method !== UserIdentity::METHOD_AZURE_AD
                || $observation->stateValidation !== 'valid')
                return;
            $observation->idTokenValidation = 'nonce_missing';
            if ($pending->nonce === null || !is_string($claims->nonce ?? null) || $claims->nonce === '')
                return;
            $observation->idTokenValidation = 'nonce_mismatch';
            if (!hash_equals($pending->nonce, $claims->nonce))
                return;

            $this->validatedClaims = $claims;
            $observation->idTokenValidation = 'valid';
            $observation->identifierSource = 'validated_id_token';
            $observation->personalAccount = strtolower($observation->tenantId) === self::PERSONAL_TENANT_ID;
        }
        catch (ExpiredException $e)
        {
            $observation->idTokenValidation = 'expired';
        }
        catch (BeforeValidException $e)
        {
            $observation->idTokenValidation = 'not_yet_valid';
        }
        catch (SignatureInvalidException $e)
        {
            $observation->idTokenValidation = 'invalid_signature';
        }
        catch (Throwable $e)
        {
            // Exception messages and bodies may contain credentials. Record only their class.
            $observation->diagnosticError = $e::class;
        }
    }

    /**
     * Select one unambiguous RSA signing key from Microsoft metadata.
     * @param stdClass $keySet Public JWKS document from the fixed Microsoft endpoint.
     * @param string $kid Key ID from the bounded, untrusted token header.
     * @return stdClass|null Matching RSA signature key, or null for missing/ambiguous keys.
     */
    private function findSigningKey(stdClass $keySet, string $kid): ?stdClass
    {
        $selected = null;
        $matches = 0;
        if (is_array($keySet->keys ?? null))
        {
            foreach ($keySet->keys as $key)
            {
                if ($key instanceof stdClass && ($key->kid ?? null) === $kid
                    && ($key->kty ?? null) === 'RSA' && ($key->use ?? 'sig') === 'sig'
                    && ($key->alg ?? 'RS256') === 'RS256')
                {
                    $selected = $key;
                    $matches++;
                }
            }
        }
        return $matches === 1 ? $selected : null;
    }

    /**
     * Fetch fixed Microsoft metadata with bounded timeouts and no redirected requests.
     *
     * @param string $url One of this class's fixed discovery or signing-key URLs.
     * @return stdClass Decoded provider document.
     * @throws \GuzzleHttp\Exception\GuzzleException When the fixed-host HTTP request fails.
     * @throws \UnexpectedValueException When the provider document is not a JSON object.
     */
    private function fetchDiagnosticJson(string $url): stdClass
    {
        if (isset($this->metadataDocuments[$url]) && time() - $this->metadataFetchedAt[$url] < self::METADATA_CACHE_SECONDS)
            return $this->metadataDocuments[$url];
        $response = $this->getHttpClient()->request('GET', $url, [
            'timeout' => self::HTTP_TIMEOUT_SECONDS,
            'connect_timeout' => 1,
            'allow_redirects' => false,
            'verify' => true,
            'auth' => null,
        ]);
        $json = JWT::jsonDecode((string)$response->getBody());
        if ($response->getStatusCode() !== 200 || !$json instanceof stdClass)
            throw new \UnexpectedValueException('Invalid Microsoft diagnostic document.');
        $this->metadataDocuments[$url] = $json;
        $this->metadataFetchedAt[$url] = time();
        return $json;
    }

    /**
     * Check identifier shape before using it to compare trusted issuer metadata.
     *
     * @param mixed $value Candidate tenant/object identifier or safe diagnostic UUID.
     * @return bool Whether the identifier has Microsoft's GUID shape.
     */
    private function isGuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value) === 1;
    }

    /**
     * Configure Microsoft's fixed authority, existing scopes, transports and logger.
     * @param array<string, mixed> $options League credentials and registered redirect URI.
     * @param array<string, mixed> $collaborators League transports and optional Monolog logger.
     * @throws \Exception When provider or logging setup fails.
     */
    public function __construct(array $options = [], array $collaborators = [])
    {
        $this->log = $collaborators['log'] ?? LogManager::createLogger('MicrosoftSSO');
        unset($collaborators['log']);
        parent::__construct($options + [
            'urlAuthorize' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
            'urlAccessToken' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
            'urlResourceOwnerDetails' => '', 'scopes' => 'openid profile offline_access User.Read',
        ], $collaborators);
    }

    /**
     * Read credentials using the application's normal config mechanism.
     * @param string $callback Registered Microsoft redirect URI.
     * @return self Microsoft provider with no changes to existing OAuth scopes.
     * @throws \Exception When configuration or logger initialization fails.
     */
    public static function fromConfig(string $callback): self
    {
        return new self(['clientId' => Config::get('OAUTH_MS_CLIENT_ID'),
            'clientSecret' => Config::get('OAUTH_MS_CLIENT_SECRET'), 'redirectUri' => $callback]);
    }

    /** @return string Require SHA-256 PKCE, including for personal Microsoft accounts. */
    protected function getPkceMethod(): string
    {
        return self::PKCE_METHOD_S256;
    }

    /**
     * Ask for optional personal-email evidence without making missing claims essential.
     * @param array<string, mixed> $options League authorization options, including the shared nonce.
     * @return array<string, mixed> OAuth request parameters; claims apply only to the ID token.
     */
    protected function getAuthorizationParameters(array $options): array
    {
        $options['claims'] = json_encode(['id_token' => ['email' => null,
            'verified_primary_email' => null, 'verified_secondary_email' => null, 'xms_edov' => null]], JSON_THROW_ON_ERROR);
        return parent::getAuthorizationParameters($options);
    }

    /**
     * Validate Microsoft authentication before applying work/personal account policy.
     * Missing work-account classification additionally requires a matching, non-guest UPN
     * and an absent or same-organization signed identity-provider claim.
     *
     * @param string $code Single-use code from the registered callback; never logged.
     * @param PendingOAuthLogin $pending Consumed attempt with valid state, nonce and PKCE.
     * @param SsoObservation $observation Safe evidence retained on either outcome.
     * @return SsoIdentity Customer-attested work email, or explicitly permitted claimed personal email.
     * @throws AuthorizationException When authentication, Graph binding or account policy fails.
     * @throws RejectedAuthorizationCodeException When Microsoft rejects the authorization code.
     */
    public function authenticate(string $code, PendingOAuthLogin $pending, SsoObservation $observation): SsoIdentity
    {
        $observation->failureStage = 'authorization code exchange';
        $this->setPkceCode($pending->pkceVerifier);
        try
        {
            $token = $this->getAccessToken('authorization_code', ['code' => $code]);
        }
        catch (IdentityProviderException $e)
        {
            $body = $e->getResponseBody();
            if (is_array($body))
            {
                // Only bounded numeric codes and UUIDs are retained. Descriptions can contain secrets.
                if (is_array($body['error_codes'] ?? null))
                {
                    foreach (array_slice($body['error_codes'], 0, 16) as $errorCode)
                    {
                        if (is_int($errorCode) && $errorCode > 0 && $errorCode < 1000000000)
                            $observation->providerErrorCodes[] = $errorCode;
                    }
                }
                if ($this->isGuid($body['trace_id'] ?? null))
                    $observation->providerTraceId = $body['trace_id'];
                if ($this->isGuid($body['correlation_id'] ?? null))
                    $observation->providerCorrelationId = $body['correlation_id'];
                if (($body['error'] ?? null) === 'invalid_grant')
                    throw new RejectedAuthorizationCodeException('The sign-in code was rejected.');
            }
            throw new AuthorizationException('Microsoft could not complete the sign-in exchange.');
        }
        $observation->failureStage = 'ID token validation';
        $this->observeIdToken($token, $pending, $observation);
        if ($this->validatedClaims === null || $observation->idTokenValidation !== 'valid')
            throw new AuthorizationException('Microsoft ID token validation failed.');

        // This branch is chosen from signature-validated claims, never an email suffix or decoded candidate.
        $personal = strtolower($this->validatedClaims->tid) === self::PERSONAL_TENANT_ID;
        if ($personal && !Config::getBool('AUTH_MS_ALLOW_PERSONAL_ACCOUNTS'))
        {
            $observation->failureStage = 'Microsoft personal account policy';
            throw new AuthorizationException('Personal Microsoft accounts are not enabled for this service.');
        }
        $observation->failureStage = 'identity lookup';
        $configuration = new UserItemRequestBuilderGetRequestConfiguration(null, null,
            new UserItemRequestBuilderGetQueryParameters(null, ['id', 'displayName', 'mail', 'userPrincipalName', 'userType']));
        $profile = $this->createGraphClient($token->getToken())->me()->get($configuration)->wait();
        if ($profile === null)
            throw new AuthorizationException('Microsoft did not return a user profile.');
        $identity = new SsoIdentity($profile->getDisplayName() ?? '',
            $profile->getMail() ?? $profile->getUserPrincipalName() ?? '', null, UserIdentity::METHOD_AZURE_AD);
        $observation->email = $identity->email;
        $observation->emailDomain = $identity->domain;
        $observation->graphObjectId = SsoObservation::diagnosticString($profile->getId());
        $observation->graphMail = SsoObservation::diagnosticString($profile->getMail());
        $observation->userPrincipalName = SsoObservation::diagnosticString($profile->getUserPrincipalName());
        // Keep the SDK value for policy. Diagnostic normalization must not turn an
        // unsupported string (such as an empty label) into missing classification.
        $accountType = $profile->getUserType();
        $observation->accountType = SsoObservation::diagnosticString($accountType);
        $observation->identityProvider = SsoObservation::diagnosticString($this->validatedClaims->idp ?? null);
        $observation->tokenEmail = SsoObservation::diagnosticString($this->validatedClaims->email ?? null);
        if ($observation->tokenEmail !== null)
            $observation->tokenEmailMatch = strcasecmp($observation->tokenEmail, $identity->email) === 0;

        if ($personal)
        {
            $observation->enforcement = 'enforced_with_personal_email_exception';
            $observation->emailAssurance = 'microsoft_personal_claimed_email';
            $observation->graphIdentityValidation = 'not_comparable';
            if ($observation->graphObjectId !== null)
            {
                if (strcasecmp($observation->objectId, $observation->graphObjectId) === 0)
                    $observation->graphIdentityValidation = 'matched';
                elseif (preg_match('/^00000000-0000-0000-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $observation->objectId) === 1
                    && preg_match('/^[0-9a-f]{16}$/iD', $observation->graphObjectId) === 1
                    && strcasecmp(substr(str_replace('-', '', $observation->objectId), -16), $observation->graphObjectId) === 0)
                    $observation->graphIdentityValidation = 'personal_id_format_difference';
            }
            // Formatting similarity is diagnostic only; it is not promoted to an identity-binding guarantee.
            $this->observePersonalEmail($identity->email, $observation);
        }
        else
        {
            $observation->failureStage = 'Microsoft organization policy';
            $observation->graphIdentityValidation = 'mismatch';
            if ($observation->graphObjectId === null || strcasecmp($observation->objectId, $observation->graphObjectId) !== 0)
                throw new AuthorizationException('Microsoft profile does not match the validated token.');
            $observation->graphIdentityValidation = 'matched';
            if ($accountType !== null && $accountType !== 'Member')
            {
                $observation->workAccountPolicy = 'rejected_classification';
                throw new AuthorizationException('Microsoft work-account classification is not permitted.');
            }
            if ($accountType === null)
            {
                // A missing label is acceptable only when the authenticated Graph
                // login name itself confirms the selected email. Do not infer Member.
                $observation->workAccountPolicy = 'missing_classification_upn_rejected';
                if ($observation->userPrincipalName === null
                    || stripos($observation->userPrincipalName, '#EXT#') !== false
                    || strcasecmp($observation->userPrincipalName, $identity->email) !== 0)
                    throw new AuthorizationException('Unclassified Microsoft work account requires a matching organizational sign-in name.');

                // Microsoft documents an omitted idp as the token issuer. Explicit
                // idp claims must name this tenant through its v2 issuer or legacy STS URI.
                // These are comparisons of signed claims, never URLs to fetch.
                $observation->workAccountPolicy = 'missing_classification_identity_provider_rejected';
                if (property_exists($this->validatedClaims, 'idp')
                    && ($observation->identityProvider === null
                        || (strcasecmp($observation->identityProvider, $this->validatedClaims->iss) !== 0
                            && strcasecmp($observation->identityProvider,
                                'https://sts.windows.net/'.$this->validatedClaims->tid.'/') !== 0)))
                    throw new AuthorizationException('Unclassified Microsoft work account requires the same organizational identity provider.');
                $observation->workAccountPolicy = 'missing_classification_pending_organization';
            }
            $mappings = $this->getDomainTenants();
            $expectedTenant = $mappings[$identity->domain] ?? null;
            $restricted = Config::getArray('AUTH_ALLOWED_USERS') !== false || Config::getArray('AUTH_ALLOWED_DOMAINS') !== false;
            if ($expectedTenant === null && $restricted)
                throw new AuthorizationException('No approved Microsoft organization is configured for this email domain.');
            if ($expectedTenant === null)
                $expectedTenant = $this->resolveDomainTenant($identity->domain);
            $observation->expectedTenantId = $expectedTenant;
            if (strcasecmp($expectedTenant, $this->validatedClaims->tid) !== 0)
                throw new AuthorizationException('Microsoft organization is not approved for this email domain.');
            $observation->workAccountPolicy = $accountType === null ? 'missing_classification_accepted' : 'member';
            $observation->emailAssurance = 'microsoft_organization_attested';
        }
        $observation->failureStage = null;
        return $identity;
    }

    /**
     * Decode and validate the standard domain => tenant configuration map.
     * @return array<string, string> Canonical customer domains mapped to approved tenant GUIDs.
     * @throws \UnexpectedValueException When a key, ID or conflicting case variant is invalid.
     */
    private function getDomainTenants(): array
    {
        $mappings = Config::getMap('AUTH_MS_DOMAIN_TENANTS');
        $result = [];
        if ($mappings !== false)
        {
            foreach ($mappings as $domain => $tenant)
            {
                $canonical = strtolower(trim($domain));
                $tenant = strtolower($tenant);
                if (!$this->isCustomerDomain($canonical) || !$this->isGuid($tenant)
                    || $tenant === self::PERSONAL_TENANT_ID
                    || (isset($result[$canonical]) && $result[$canonical] !== $tenant))
                    throw new \UnexpectedValueException('Invalid domain-to-tenant entry in AUTH_MS_DOMAIN_TENANTS.');
                $result[$canonical] = $tenant;
            }
        }
        return $result;
    }

    /**
     * Resolve a customer domain through Microsoft's fixed public discovery host.
     * Used by unrestricted authentication and the maintenance CLI; never approves a changed pin.
     * @param string $domain ASCII DNS domain, never an arbitrary metadata URL.
     * @return string Concrete organizational tenant GUID.
     * @throws \Exception When the input or Microsoft's public document is invalid or unavailable.
     */
    public function resolveDomainTenant(string $domain): string
    {
        $domain = strtolower(trim($domain));
        if (!$this->isCustomerDomain($domain))
            throw new \InvalidArgumentException('Use an ASCII customer DNS domain.');
        $response = $this->getHttpClient()->request('GET',
            'https://login.microsoftonline.com/'.rawurlencode($domain).'/v2.0/.well-known/openid-configuration', [
                'timeout' => 10, 'connect_timeout' => 3, 'allow_redirects' => false,
                'http_errors' => false, 'verify' => true, 'auth' => null, 'headers' => ['Accept' => 'application/json'],
            ]);
        $metadata = json_decode((string)$response->getBody(), false, 512, JSON_THROW_ON_ERROR);
        if ($response->getStatusCode() !== 200 || !$metadata instanceof stdClass
            || !is_string($metadata->issuer ?? null)
            || preg_match('~^https://login\\.microsoftonline\\.com/([0-9a-f-]{36})/v2\\.0$~iD', $metadata->issuer, $matches) !== 1
            || !$this->isGuid($matches[1]))
            throw new \RuntimeException('Microsoft discovery did not return a concrete Microsoft issuer.');
        $tenant = strtolower($matches[1]);
        if ($tenant === self::PERSONAL_TENANT_ID
            || ($metadata->jwks_uri ?? null) !== 'https://login.microsoftonline.com/'.$tenant.'/discovery/v2.0/keys')
            throw new \RuntimeException('Microsoft discovery did not return consistent organizational metadata.');
        return $tenant;
    }

    /**
     * Check DNS input before it is used as a path on Microsoft's fixed host.
     * @param string $domain Canonical ASCII domain.
     * @return bool Whether the value is a hostname rather than a URL, email or IP address.
     */
    private function isCustomerDomain(string $domain): bool
    {
        return str_contains($domain, '.') && !str_ends_with($domain, '.')
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && filter_var($domain, FILTER_VALIDATE_IP) === false;
    }

    /**
     * Record optional personal-email evidence without changing the temporary trust policy.
     * @param string $email Address accepted from the authenticated Graph response.
     * @param SsoObservation $observation Safe evidence from signature-validated ID-token claims only.
     * @return void Missing or malformed optional evidence is diagnostic, never an email rejection.
     */
    private function observePersonalEmail(string $email, SsoObservation $observation): void
    {
        $claims = $this->validatedClaims;
        $observation->emailEvidenceStatus = 'not_returned';
        $observation->verifiedPrimaryEmail = SsoObservation::diagnosticString($claims->verified_primary_email ?? null);
        if ($observation->verifiedPrimaryEmail !== null)
        {
            $observation->emailEvidenceStatus = 'observed';
            $observation->verifiedPrimaryEmailMatch = strcasecmp($observation->verifiedPrimaryEmail, $email) === 0;
        }
        $secondary = $claims->verified_secondary_email ?? null;
        if (is_string($secondary))
            $secondary = [$secondary];
        if (is_array($secondary))
        {
            $observation->verifiedSecondaryEmailMatch = false;
            foreach (array_slice($secondary, 0, 16) as $candidate)
            {
                $address = SsoObservation::diagnosticString($candidate);
                if ($address !== null)
                {
                    $observation->verifiedSecondaryEmails[] = $address;
                    if (strcasecmp($address, $email) === 0)
                        $observation->verifiedSecondaryEmailMatch = true;
                }
                else
                    $observation->emailEvidenceStatus = 'malformed';
            }
            if ($observation->emailEvidenceStatus !== 'malformed')
                $observation->emailEvidenceStatus = 'observed';
        }
        elseif ($secondary !== null)
            $observation->emailEvidenceStatus = 'malformed';
        if (is_bool($claims->xms_edov ?? null))
        {
            $observation->emailDomainOwnerVerified = $claims->xms_edov;
            if ($observation->emailEvidenceStatus !== 'malformed')
                $observation->emailEvidenceStatus = 'observed';
        }
        if ((isset($claims->verified_primary_email) && $observation->verifiedPrimaryEmail === null)
            || (isset($claims->xms_edov) && !is_bool($claims->xms_edov)))
            $observation->emailEvidenceStatus = 'malformed';
    }

    /**
     * Build the existing Graph SDK with bearer-host restrictions and bounded requests.
     * @param string $accessToken Opaque Graph credential; never decoded or logged.
     * @return GraphServiceClient SDK client preserving its /me URL replacement middleware.
     */
    protected function createGraphClient(string $accessToken): GraphServiceClient
    {
        $tokenProvider = new class($accessToken) implements AccessTokenProvider {
            private string $accessToken;
            private AllowedHostsValidator $allowedHostsValidator;

            /** @param string $accessToken Opaque credential restricted to Microsoft's Graph host. */
            public function __construct(string $accessToken)
            {
                $this->accessToken = $accessToken;
                $this->allowedHostsValidator = new AllowedHostsValidator(['graph.microsoft.com']);
            }

            /**
             * Supply the bearer credential to the SDK's host-checking authentication boundary.
             * @param string $url Graph request URL checked by the enclosing SDK provider.
             * @param array<string, mixed> $additionalAuthenticationContext SDK authentication context.
             * @return Promise Resolved bearer credential; no additional network requests.
             */
            public function getAuthorizationTokenAsync(string $url, array $additionalAuthenticationContext = []): Promise
            {
                return new FulfilledPromise($this->accessToken);
            }

            /** @return AllowedHostsValidator Restrict the credential to graph.microsoft.com. */
            public function getAllowedHostsValidator(): AllowedHostsValidator
            {
                return $this->allowedHostsValidator;
            }
        };
        $stack = GraphClientFactory::getDefaultHandlerStack();
        $stack->remove(GraphRetryHandler::HANDLER_NAME);
        $client = GraphClientFactory::createWithConfig(['handler' => $stack,
            'timeout' => self::HTTP_TIMEOUT_SECONDS, 'connect_timeout' => 1, 'allow_redirects' => false, 'verify' => true]);
        return GraphServiceClient::createWithRequestAdapter(new GraphRequestAdapter(
            new BaseBearerTokenAuthenticationProvider($tokenProvider), $client));
    }
}
