<?php

namespace rizwanjiwan\common\classes;

/**
 * Safe authentication evidence for logs and optional session diagnostics.
 *
 * Providers calculate their own evidence. This record only serializes it.
 * Tokens, authorization codes, state, nonces and PKCE verifiers never belong here.
 * Authentication decisions use validated provider results, not restored observations.
 */
final class SsoObservation
{
    public const SESSION_KEY = 'commonpub_sso_observation';
    private const VERSION = 2;
    private const MAX_FIELD_LENGTH = 512;

    public readonly int $method;
    public readonly int $observedAt;
    public string $enforcement = 'enforced';
    public ?string $requestId = null;
    public ?string $loginId = null;
    public bool $authenticatedSessionPresent = false;
    public string $stateValidation = 'not_observed';
    public string $idTokenValidation = 'not_observed';
    public string $identifierSource = 'unavailable';
    public ?string $subject = null;
    public ?string $hostedDomain = null;
    public ?bool $emailVerified = null;
    public string $googleOrganizationEvidence = 'not_observed';
    public ?string $tenantId = null;
    public ?string $expectedTenantId = null;
    public ?string $objectId = null;
    public ?string $issuer = null;
    public ?string $graphObjectId = null;
    public ?string $accountType = null;
    /** @var string Provider classification outcome; the application allowlist decision is recorded separately. */
    public string $workAccountPolicy = 'not_observed';
    /** @var string|null Microsoft idp claim from a fully validated ID token, never a decoded candidate. */
    public ?string $identityProvider = null;
    public string $graphIdentityValidation = 'not_observed';
    public ?string $userPrincipalName = null;
    public ?string $email = null;
    public ?string $emailDomain = null;
    public string $emailAssurance = 'not_established';
    public ?bool $personalAccount = null;
    public ?string $tokenEmail = null;
    public ?string $graphMail = null;
    public ?bool $tokenEmailMatch = null;
    public ?string $verifiedPrimaryEmail = null;
    public ?bool $verifiedPrimaryEmailMatch = null;
    /** @var string[] Bounded optional signed claims; presence does not change personal-account policy. */
    public array $verifiedSecondaryEmails = [];
    public ?bool $verifiedSecondaryEmailMatch = null;
    /** @var bool|null Domain-owner evidence, not proof that a user can access a particular mailbox. */
    public ?bool $emailDomainOwnerVerified = null;
    public string $emailEvidenceStatus = 'not_observed';
    /** @var int[] Bounded numeric Microsoft codes, never raw error bodies or descriptions. */
    public array $providerErrorCodes = [];
    public ?string $providerTraceId = null;
    public ?string $providerCorrelationId = null;
    public string $legacyAuthorization = 'not_reached';
    public ?string $failureStage = null;
    public ?string $diagnosticError = null;
    public string $sessionRenewal = 'not_attempted';
    public string $pkce = 'not_observed';

    /**
     * Start a safe record before callback processing or restore its original timestamp.
     * @param int $method UserIdentity sign-in method.
     * @param int|null $observedAt Original Unix timestamp when restoring session metadata.
     */
    public function __construct(int $method, ?int $observedAt = null)
    {
        $this->method = $method;
        $this->observedAt = $observedAt ?? time();
    }

    /**
     * Bound one optional provider string before it reaches a log.
     * @param mixed $value Provider or session-boundary attribute.
     * @return string|null Single-line nonempty text, or null for malformed/oversized values.
     */
    public static function diagnosticString(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_FIELD_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $value) !== 0)
            return null;
        return $value;
    }

    /**
     * Serialize safe evidence at the session boundary.
     * @return array<string, mixed> Versioned metadata containing no OAuth secrets.
     */
    public function toSession(): array
    {
        return ['version' => self::VERSION] + get_object_vars($this);
    }

    /**
     * Restore optional metadata without rejecting an otherwise valid existing session.
     * Version-one observations remain readable during the enforcement upgrade.
     * @param mixed $data Serialized session metadata, possibly absent or from an old deployment.
     * @return self|null Safe restored evidence, or null when its shape/version is invalid.
     */
    public static function fromSession(mixed $data): ?self
    {
        if (!is_array($data) || !in_array($data['version'] ?? null, [1, self::VERSION], true)
            || !is_int($data['method'] ?? null) || !is_int($data['observedAt'] ?? null))
            return null;
        $observation = new self($data['method'], $data['observedAt']);
        if ($data['version'] === 1)
            $observation->enforcement = 'observation_only';
        foreach (get_object_vars($observation) as $property => $default)
        {
            if ($property !== 'method' && $property !== 'observedAt' && array_key_exists($property, $data))
            {
                $value = $data[$property];
                if (is_string($default))
                {
                    if (self::diagnosticString($value) === null)
                        return null;
                }
                elseif (is_bool($default))
                {
                    if (!is_bool($value))
                        return null;
                }
                elseif (is_array($default))
                {
                    if (!is_array($value) || !array_is_list($value) || count($value) > 16)
                        return null;
                    foreach ($value as $entry)
                    {
                        if ($property === 'providerErrorCodes')
                        {
                            if (!is_int($entry) || $entry < 1 || $entry >= 1000000000)
                                return null;
                        }
                        elseif (self::diagnosticString($entry) === null)
                            return null;
                    }
                }
                elseif ($value !== null)
                {
                    $boolean = in_array($property, ['emailVerified', 'personalAccount', 'tokenEmailMatch',
                        'verifiedPrimaryEmailMatch', 'verifiedSecondaryEmailMatch', 'emailDomainOwnerVerified'], true);
                    if (($boolean && !is_bool($value)) || (!$boolean && self::diagnosticString($value) === null))
                        return null;
                }
                $observation->$property = $value;
            }
        }
        return $observation;
    }

    /**
     * Render searchable JSON fields, keeping decoded candidates explicitly unverified.
     * @return array<string, mixed> Safe payload for the production message-only formatter.
     */
    public function toLog(): array
    {
        $unverified = $this->identifierSource === 'unverified_id_token';
        return [
            'version' => self::VERSION, 'enforcement' => $this->enforcement,
            'provider' => match ($this->method) {
                UserIdentity::METHOD_GOOGLE => 'google',
                UserIdentity::METHOD_AZURE_AD => 'microsoft',
                default => 'unknown',
            },
            'observed_at' => $this->observedAt, 'request_id' => $this->requestId,
            'login_id' => $this->loginId, 'authenticated_session_present' => $this->authenticatedSessionPresent,
            'email' => $this->email, 'email_domain' => $this->emailDomain, 'email_assurance' => $this->emailAssurance,
            'state_validation' => $this->stateValidation, 'id_token_validation' => $this->idTokenValidation,
            'identifier_source' => $this->identifierSource,
            'subject' => $unverified ? null : $this->subject, 'tenant_id' => $unverified ? null : $this->tenantId,
            'object_id' => $unverified ? null : $this->objectId, 'issuer' => $unverified ? null : $this->issuer,
            'unverified_subject' => $unverified ? $this->subject : null,
            'unverified_tenant_id' => $unverified ? $this->tenantId : null,
            'unverified_object_id' => $unverified ? $this->objectId : null,
            'unverified_issuer' => $unverified ? $this->issuer : null,
            'expected_tenant_id' => $this->expectedTenantId,
            'google_hosted_domain' => $this->hostedDomain, 'google_email_verified' => $this->emailVerified,
            'google_organization_evidence' => $this->googleOrganizationEvidence,
            'graph_object_id' => $this->graphObjectId, 'account_type' => $this->accountType,
            'microsoft_work_account_policy' => $this->workAccountPolicy,
            'microsoft_identity_provider' => $this->identityProvider,
            'graph_identity_validation' => $this->graphIdentityValidation,
            'user_principal_name' => $this->userPrincipalName, 'personal_account' => $this->personalAccount,
            'microsoft_token_email' => $this->tokenEmail, 'microsoft_graph_mail' => $this->graphMail,
            'microsoft_token_email_matches_identity' => $this->tokenEmailMatch,
            'microsoft_verified_primary_email' => $this->verifiedPrimaryEmail,
            'microsoft_verified_primary_email_matches_identity' => $this->verifiedPrimaryEmailMatch,
            'microsoft_verified_secondary_emails' => $this->verifiedSecondaryEmails,
            'microsoft_verified_secondary_email_matches_identity' => $this->verifiedSecondaryEmailMatch,
            'microsoft_email_domain_owner_verified' => $this->emailDomainOwnerVerified,
            'microsoft_email_evidence_status' => $this->emailEvidenceStatus,
            'provider_error_codes' => $this->providerErrorCodes, 'provider_trace_id' => $this->providerTraceId,
            'provider_correlation_id' => $this->providerCorrelationId,
            'pkce' => $this->pkce, 'legacy_authorization' => $this->legacyAuthorization,
            'failure_stage' => $this->failureStage, 'diagnostic_error' => $this->diagnosticError,
            'session_renewal' => $this->sessionRenewal,
        ];
    }
}
