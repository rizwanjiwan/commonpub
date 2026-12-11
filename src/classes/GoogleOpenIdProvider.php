<?php

namespace rizwanjiwan\common\classes;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use League\OAuth2\Client\Provider\Google;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use Monolog\Logger;
use rizwanjiwan\common\classes\exceptions\AuthorizationException;
use rizwanjiwan\common\classes\exceptions\RejectedAuthorizationCodeException;
use rizwanjiwan\common\interfaces\SsoProvider;
use stdClass;

/** Google OIDC authentication and authoritative Gmail/Workspace email policy. */
class GoogleOpenIdProvider extends Google implements SsoProvider
{
    private const KEYS_URL = 'https://www.googleapis.com/oauth2/v3/certs';
    private const MAX_TOKEN_LENGTH = 32768;
    private const SIGNING_KEYS_CACHE_SECONDS = 300;
    private Logger $log;
    /** @var array<string, \Firebase\JWT\Key>|null Public signing keys cached within this provider. */
    private ?array $signingKeys = null;
    private int $signingKeysFetchedAt = 0;

    /**
     * Configure the existing League transport and the production logger.
     * @param array<string, mixed> $options League client credentials and registered redirect URI.
     * @param array<string, mixed> $collaborators League transports and optional Monolog logger.
     * @throws \Exception When provider or logger initialization fails.
     */
    public function __construct(array $options = [], array $collaborators = [])
    {
        $this->log = $collaborators['log'] ?? LogManager::createLogger('GoogleSSO');
        unset($collaborators['log']);
        parent::__construct($options, $collaborators);
    }

    /**
     * Read credentials through the standard application configuration.
     * @param string $callback Registered Google redirect URI.
     * @return self Configured Google provider.
     * @throws \Exception When configuration or logger initialization fails.
     */
    public static function fromConfig(string $callback): self
    {
        return new self(['clientId' => Config::get('OAUTH_GOOGLE_CLIENT_ID'),
            'clientSecret' => Config::get('OAUTH_GOOGLE_CLIENT_SECRET'), 'redirectUri' => $callback]);
    }

    /** @return string Require League's SHA-256 PKCE implementation for new logins. */
    protected function getPkceMethod(): string
    {
        return self::PKCE_METHOD_S256;
    }

    /**
     * Preserve the existing authenticated profile endpoint.
     * @param AccessToken $token Credential issued for this server's code exchange.
     * @return string Fixed Google UserInfo URL.
     */
    public function getResourceOwnerDetailsUrl(AccessToken $token): string
    {
        return 'https://www.googleapis.com/oauth2/v3/userinfo';
    }

    /**
     * Exchange a browser-bound code and require authoritative Google email evidence.
     * @param string $code Single-use authorization code; never logged.
     * @param PendingOAuthLogin $pending Consumed attempt with validated state, nonce and PKCE.
     * @param SsoObservation $observation Safe evidence retained on success or failure.
     * @return SsoIdentity Verified Gmail/Workspace email and matching profile.
     * @throws AuthorizationException When exchange, token, profile or email checks fail.
     * @throws RejectedAuthorizationCodeException When Google rejects the sign-in code.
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
            if (is_array($body) && ($body['error'] ?? null) === 'invalid_grant')
                throw new RejectedAuthorizationCodeException('The sign-in code was rejected.');
            throw new AuthorizationException('Google could not complete the sign-in exchange.');
        }

        $observation->failureStage = 'ID token validation';
        $observation->idTokenValidation = 'malformed';
        try
        {
            $idToken = $token->getValues()['id_token'] ?? null;
            if (!is_string($idToken) || strlen($idToken) > self::MAX_TOKEN_LENGTH)
                throw new AuthorizationException('Google did not return a valid ID token.');
            $parts = explode('.', $idToken);
            if (count($parts) !== 3)
                throw new AuthorizationException('Google did not return a valid ID token.');
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[0]));
            $claims = JWT::jsonDecode(JWT::urlsafeB64Decode($parts[1]));
            if (!$header instanceof stdClass || !$claims instanceof stdClass)
                throw new AuthorizationException('Google did not return valid token claims.');
            $observation->identifierSource = 'unverified_id_token';
            $observation->subject = SsoObservation::diagnosticString($claims->sub ?? null);
            $observation->issuer = SsoObservation::diagnosticString($claims->iss ?? null);
            $observation->idTokenValidation = 'invalid_claims';
            if (($header->alg ?? null) !== 'RS256' || !is_string($header->kid ?? null)
                || $header->kid === '' || $observation->subject === null
                || !is_int($claims->exp ?? null) || !is_int($claims->iat ?? null)
                || $claims->exp <= $claims->iat || (isset($claims->nbf) && !is_int($claims->nbf)))
                throw new AuthorizationException('Google token claims are invalid.');
            $observation->idTokenValidation = 'issuer_mismatch';
            if ($claims->iss !== 'https://accounts.google.com' && $claims->iss !== 'accounts.google.com')
                throw new AuthorizationException('Google token issuer is invalid.');
            $observation->idTokenValidation = 'audience_mismatch';
            if (($claims->aud ?? null) !== $this->clientId || empty($this->clientId)
                || (isset($claims->azp) && $claims->azp !== $this->clientId))
                throw new AuthorizationException('Google token audience is invalid.');
            $observation->idTokenValidation = 'key_fetch_failed';
            $keys = $this->getSigningKeys();
            if (!isset($keys[$header->kid]))
                $keys = $this->getSigningKeys(true);
            $observation->idTokenValidation = 'invalid_signature';
            $claims = JWT::decode($idToken, $keys);
            $observation->idTokenValidation = 'not_yet_valid';
            if ($claims->iat > time())
                throw new AuthorizationException('Google token is not yet valid.');
            $observation->idTokenValidation = 'nonce_mismatch';
            if ($pending->method !== UserIdentity::METHOD_GOOGLE || $observation->stateValidation !== 'valid'
                || $pending->nonce === null || !is_string($claims->nonce ?? null)
                || !hash_equals($pending->nonce, $claims->nonce))
                throw new AuthorizationException('Google token does not match the sign-in attempt.');
        }
        catch (ExpiredException $e)
        {
            $observation->idTokenValidation = 'expired';
            throw new AuthorizationException('Google token has expired.');
        }
        catch (BeforeValidException $e)
        {
            $observation->idTokenValidation = 'not_yet_valid';
            throw new AuthorizationException('Google token is not yet valid.');
        }
        catch (SignatureInvalidException $e)
        {
            $observation->idTokenValidation = 'invalid_signature';
            throw new AuthorizationException('Google token signature is invalid.');
        }
        $observation->idTokenValidation = 'valid';
        $observation->identifierSource = 'validated_id_token';
        $observation->failureStage = 'Google email verification';
        $observation->hostedDomain = SsoObservation::diagnosticString($claims->hd ?? null);
        $observation->emailVerified = is_bool($claims->email_verified ?? null) ? $claims->email_verified : null;
        if (!is_string($claims->email ?? null))
            throw new AuthorizationException('Google did not return an email address.');
        $identity = new SsoIdentity('', $claims->email, null, UserIdentity::METHOD_GOOGLE);
        $observation->email = $identity->email;
        $observation->emailDomain = $identity->domain;
        $observation->googleOrganizationEvidence = 'email_not_authoritative';
        if ($observation->emailVerified !== true
            || ($identity->domain !== 'gmail.com' && $observation->hostedDomain === null))
            throw new AuthorizationException('Google cannot verify ownership of this email address.');
        $observation->emailAssurance = $identity->domain === 'gmail.com' ? 'google_gmail' : 'google_workspace';
        $observation->googleOrganizationEvidence = $observation->hostedDomain === null
            ? 'verified_gmail' : 'hosted_domain_and_verified_email';
        // UserIdentity's email-specific list takes precedence over its domain list.
        $domains = Config::getArray('AUTH_ALLOWED_DOMAINS');
        if (Config::getArray('AUTH_ALLOWED_USERS') === false && $domains !== false && $identity->domain !== 'gmail.com'
            && ($observation->hostedDomain === null || !in_array(strtolower($observation->hostedDomain), $domains, true)))
            throw new AuthorizationException('Google hosted domain is not authorized.');

        $observation->failureStage = 'identity lookup';
        $profile = $this->getResourceOwner($token);
        if ($profile->getId() !== $claims->sub)
            throw new AuthorizationException('Google profile does not match the validated token.');
        $observation->failureStage = null;
        return new SsoIdentity($profile->getName() ?? '', $identity->email, $profile->getAvatar(), UserIdentity::METHOD_GOOGLE);
    }

    /**
     * Cache trusted public keys within this provider, refreshing unknown IDs once.
     * @param bool $refresh Bypass cached keys during signing-key rotation.
     * @return array<string, \Firebase\JWT\Key> Keys pinned to RS256.
     * @throws \Exception When the fixed HTTPS endpoint fails or returns malformed keys.
     */
    private function getSigningKeys(bool $refresh = false): array
    {
        if ($this->signingKeys === null || $refresh || time() - $this->signingKeysFetchedAt >= self::SIGNING_KEYS_CACHE_SECONDS)
        {
            $response = $this->getHttpClient()->request('GET', self::KEYS_URL,
                ['timeout' => 2, 'connect_timeout' => 1, 'allow_redirects' => false, 'verify' => true, 'auth' => null]);
            $document = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            if ($response->getStatusCode() !== 200 || !is_array($document) || !is_array($document['keys'] ?? null))
                throw new AuthorizationException('Google signing keys are unavailable.');
            $this->signingKeys = JWK::parseKeySet($document, 'RS256');
            $this->signingKeysFetchedAt = time();
            try
            {
                $this->log->debug('Fetched Google public signing keys.');
            }
            catch (\Throwable $e)
            {
                // Key validation remains mandatory even when optional debug logging is unavailable.
            }
        }
        return $this->signingKeys;
    }
}
