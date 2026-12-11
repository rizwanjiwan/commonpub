<?php

namespace rizwanjiwan\common\classes;

/**
 * Accumulates optional SSO diagnostics as the real callback progresses.
 *
 * These fields are observations, never authorization inputs. Mutable fields let
 * failures retain the evidence collected before the legacy login path stopped.
 * Tokens, authorization codes, state, nonces, and PKCE verifiers do not belong here.
 */
final class SsoObservation
{
    public const SESSION_KEY = 'commonpub_sso_observation';
    private const VERSION = 1;
    private const MAX_FIELD_LENGTH = 512;

    public readonly int $method;
    public readonly int $observedAt;
    /** @var string Diagnostic browser-binding category; never enforced during this rollout. */
    public string $stateValidation = 'not_observed';
    /** @var string Complete Microsoft ID-token diagnostic, including nonce and browser binding. */
    public string $idTokenValidation = 'not_applicable';
    /** @var string Trust label for the subject and Microsoft identifier candidates below. */
    public string $identifierSource = 'unavailable';
    /** @var string|null Google UserInfo subject, or a Microsoft candidate until token validation succeeds. */
    public ?string $subject = null;
    public ?string $hostedDomain = null;
    public ?bool $emailVerified = null;
    /** @var string|null Microsoft tenant candidate; verified only when idTokenValidation is "valid". */
    public ?string $tenantId = null;
    /** @var string|null Microsoft object candidate; verified only when idTokenValidation is "valid". */
    public ?string $objectId = null;
    public ?string $issuer = null;
    public ?string $graphObjectId = null;
    public ?string $accountType = null;
    public string $graphIdentityValidation = 'not_observed';
    public ?string $userPrincipalName = null;
    public ?string $email = null;
    public ?string $emailDomain = null;
    public ?bool $personalAccount = null;
    public string $legacyAuthorization = 'not_reached';
    public ?string $failureStage = null;
    /** @var string|null Safe diagnostic category or exception class; never an exception message. */
    public ?string $diagnosticError = null;
    public string $sessionRenewal = 'not_attempted';
    /** @var string Whether the pending request contained a PKCE verifier; production leaves it disabled. */
    public string $pkce = 'disabled';

    /**
     * Start a diagnostic record independently of authentication and application roles.
     *
     * @param int $method UserIdentity sign-in method.
     * @param int|null $observedAt Original observation timestamp when restoring a session.
     */
    public function __construct(int $method, ?int $observedAt = null)
    {
        $this->method = $method;
        $this->observedAt = $observedAt ?? time();
        $this->idTokenValidation = $method === UserIdentity::METHOD_AZURE_AD ? 'not_observed' : 'not_applicable';
    }

    /**
     * Accept a bounded, single-line provider attribute for diagnostics only.
     *
     * @param mixed $value Attribute from a provider or serialized session boundary.
     * @return string|null Original text, or null for missing, malformed, or oversized data.
     */
    public static function diagnosticString(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_FIELD_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $value) !== 0)
            return null;
        return $value;
    }

    /**
     * Serialize optional diagnostics at the PHP session boundary.
     *
     * @return array<string, int|string|bool|null> Versioned diagnostic record, with no flow secrets.
     */
    public function toSession(): array
    {
        return ['version' => self::VERSION] + get_object_vars($this);
    }

    /**
     * Restore optional diagnostics without changing legacy session acceptance.
     *
     * @param mixed $data Session payload; absent and incompatible versions are normal.
     * @return self|null Restored diagnostic record, or null when any field is malformed.
     */
    public static function fromSession(mixed $data): ?self
    {
        if (!is_array($data) || ($data['version'] ?? null) !== self::VERSION
            || !is_int($data['method'] ?? null) || !is_int($data['observedAt'] ?? null))
            return null;

        $observation = new self($data['method'], $data['observedAt']);
        foreach (['stateValidation', 'idTokenValidation', 'identifierSource', 'graphIdentityValidation',
            'legacyAuthorization', 'sessionRenewal', 'pkce'] as $property)
        {
            $value = self::diagnosticString($data[$property] ?? null);
            if ($value === null)
                return null;
            $observation->$property = $value;
        }
        foreach (['subject', 'hostedDomain', 'tenantId', 'objectId', 'issuer', 'graphObjectId', 'accountType',
            'userPrincipalName', 'email', 'emailDomain', 'failureStage', 'diagnosticError'] as $property)
        {
            $value = $data[$property] ?? null;
            if ($value !== null && self::diagnosticString($value) === null)
                return null;
            $observation->$property = $value;
        }
        foreach (['emailVerified', 'personalAccount'] as $property)
        {
            $value = $data[$property] ?? null;
            if ($value !== null && !is_bool($value))
                return null;
            $observation->$property = $value;
        }
        return $observation;
    }

    /**
     * Render a readable log payload, separating unverified token candidates from verified IDs.
     *
     * @return array<string, int|string|bool|null> Production audit fields suitable for JSON logging.
     */
    public function toLog(): array
    {
        $unverified = $this->identifierSource === 'unverified_id_token';
        $googleEvidence = 'not_observed';
        if ($this->method === UserIdentity::METHOD_GOOGLE && $this->identifierSource === 'authenticated_userinfo')
        {
            $googleEvidence = 'no_hosted_domain';
            if ($this->hostedDomain !== null)
                $googleEvidence = $this->emailVerified === true ? 'hosted_domain_and_verified_email' : 'email_not_verified';
        }

        return [
            'version' => self::VERSION,
            'enforcement' => 'observation_only',
            'provider' => match ($this->method) {
                UserIdentity::METHOD_GOOGLE => 'google',
                UserIdentity::METHOD_AZURE_AD => 'microsoft',
                default => 'unknown',
            },
            'observed_at' => $this->observedAt,
            'email' => $this->email,
            'email_domain' => $this->emailDomain,
            'state_validation' => $this->stateValidation,
            'id_token_validation' => $this->idTokenValidation,
            'identifier_source' => $this->identifierSource,
            'subject' => $unverified ? null : $this->subject,
            'tenant_id' => $unverified ? null : $this->tenantId,
            'object_id' => $unverified ? null : $this->objectId,
            'issuer' => $unverified ? null : $this->issuer,
            'unverified_subject' => $unverified ? $this->subject : null,
            'unverified_tenant_id' => $unverified ? $this->tenantId : null,
            'unverified_object_id' => $unverified ? $this->objectId : null,
            'unverified_issuer' => $unverified ? $this->issuer : null,
            'google_hosted_domain' => $this->hostedDomain,
            'google_email_verified' => $this->emailVerified,
            'google_organization_evidence' => $googleEvidence,
            'graph_object_id' => $this->graphObjectId,
            'account_type' => $this->accountType,
            'graph_identity_validation' => $this->graphIdentityValidation,
            'user_principal_name' => $this->userPrincipalName,
            'personal_account' => $this->personalAccount,
            'pkce' => $this->pkce,
            'legacy_authorization' => $this->legacyAuthorization,
            'failure_stage' => $this->failureStage,
            'diagnostic_error' => $this->diagnosticError,
            'session_renewal' => $this->sessionRenewal,
        ];
    }
}
