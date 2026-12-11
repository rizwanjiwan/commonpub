<?php

namespace rizwanjiwan\common\classes;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Token\AccessTokenInterface;
use stdClass;
use Throwable;

/**
 * Adds best-effort Microsoft ID-token diagnostics to the existing League provider.
 *
 * This observer never makes the application's authorization decision. In
 * particular, a tenant ID is evidence to review, not an approved tenant or role.
 */
class MicrosoftOpenIdProvider extends GenericProvider
{
    public const PERSONAL_TENANT_ID = '9188040d-6c67-4c5b-b112-36a304b66dad';
    private const DISCOVERY_URL = 'https://login.microsoftonline.com/common/v2.0/.well-known/openid-configuration';
    private const KEYS_URL = 'https://login.microsoftonline.com/common/discovery/v2.0/keys';
    private const ISSUER_TEMPLATE = 'https://login.microsoftonline.com/{tenantid}/v2.0';
    private const MAX_TOKEN_LENGTH = 32768;
    private const HTTP_TIMEOUT_SECONDS = 2;

    /**
     * Inspect an ID token without letting missing data or validation failures reject login.
     *
     * Only a completely validated token populates the verified identifier fields
     * in the log payload. Candidate fields remain explicitly unverified on failure.
     * Graph access tokens are opaque API credentials and are never decoded here.
     *
     * @param AccessTokenInterface $token Token endpoint response from the real code exchange.
     * @param PendingOAuthLogin|null $pending Consumed browser attempt, if available.
     * @param SsoObservation $observation Diagnostic record to populate; never an authorization input.
     * @return void All added validation and transport failures become diagnostic categories.
     */
    public function observeIdToken(AccessTokenInterface $token, ?PendingOAuthLogin $pending, SsoObservation $observation): void
    {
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
            if (($claims->aud ?? null) !== $this->clientId)
                return;

            $observation->idTokenValidation = 'key_fetch_failed';
            $discovery = $this->fetchDiagnosticJson(self::DISCOVERY_URL);
            if (($discovery->issuer ?? null) !== self::ISSUER_TEMPLATE
                || ($discovery->jwks_uri ?? null) !== self::KEYS_URL)
                return;
            $keySet = $this->fetchDiagnosticJson(self::KEYS_URL);
            $observation->idTokenValidation = 'key_not_found';
            $selectedKey = null;
            if (is_array($keySet->keys ?? null))
            {
                foreach ($keySet->keys as $key)
                {
                    if ($key instanceof stdClass && ($key->kid ?? null) === $header->kid
                        && ($key->kty ?? null) === 'RSA' && ($key->use ?? 'sig') === 'sig'
                        && ($key->alg ?? 'RS256') === 'RS256')
                        $selectedKey = $key;
                }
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
     * Fetch fixed Microsoft metadata with bounded timeouts and no redirected requests.
     *
     * @param string $url One of this class's fixed discovery or signing-key URLs.
     * @return stdClass Decoded provider document.
     * @throws \GuzzleHttp\Exception\GuzzleException When the optional HTTP request fails.
     * @throws \UnexpectedValueException When the provider document is not a JSON object.
     */
    private function fetchDiagnosticJson(string $url): stdClass
    {
        $response = $this->getHttpClient()->request('GET', $url, [
            'timeout' => self::HTTP_TIMEOUT_SECONDS,
            'connect_timeout' => 1,
            'allow_redirects' => false,
            'verify' => true,
        ]);
        $json = JWT::jsonDecode((string)$response->getBody());
        if ($response->getStatusCode() !== 200 || !$json instanceof stdClass)
            throw new \UnexpectedValueException('Invalid Microsoft diagnostic document.');
        return $json;
    }

    /**
     * Check identifier shape before using it to compare trusted issuer metadata.
     *
     * @param string|null $value Candidate tenant or object identifier.
     * @return bool Whether the identifier has Microsoft's GUID shape.
     */
    private function isGuid(?string $value): bool
    {
        return $value !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value) === 1;
    }
}
