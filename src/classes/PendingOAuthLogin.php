<?php

namespace rizwanjiwan\common\classes;

/**
 * Keeps one browser's pending OAuth attempt together for enforced callback checks.
 *
 * State, nonce, and the optional PKCE verifier are secrets. They stay in the
 * server-side session and must never be included in an observation or log.
 */
final class PendingOAuthLogin
{
    public const SESSION_KEY = 'commonpub_oauth_pending';
    public const CONSUMED_STATE_KEY = 'commonpub_oauth_consumed_state';
    public const CONSUMED_LOGIN_ID_KEY = 'commonpub_oauth_consumed_login_id';
    public const MAX_AGE_SECONDS = 600;
    public const MAX_STATE_LENGTH = 512;

    public readonly int $method;
    public readonly string $callback;
    public readonly string $state;
    public readonly int $createdAt;
    public readonly ?string $nonce;
    public readonly ?string $pkceVerifier;
    /** @var string|null Random diagnostic identifier, independent of state and other flow secrets. */
    public readonly ?string $loginId;

    /**
     * Describe the exact authorization request sent to the provider.
     *
     * @param int $method UserIdentity sign-in method.
     * @param string $callback Configured redirect URI, never a callback query parameter.
     * @param string $state State generated while constructing the authorization URL.
     * @param int $createdAt Unix timestamp when the request was created.
     * @param string|null $nonce ID-token nonce; required for new enforced callbacks.
     * @param string|null $pkceVerifier Library-generated S256 verifier; required for new callbacks.
     * @param string|null $loginId Optional random correlation ID; old pending attempts omit it.
     */
    public function __construct(int $method, string $callback, string $state, int $createdAt, ?string $nonce, ?string $pkceVerifier = null, ?string $loginId = null)
    {
        $this->method = $method;
        $this->callback = $callback;
        $this->state = $state;
        $this->createdAt = $createdAt;
        $this->nonce = $nonce;
        $this->pkceVerifier = $pkceVerifier;
        $this->loginId = $loginId;
    }

    /**
     * Serialize only at the PHP session boundary, without storing a PHP object.
     *
     * @return array<string, int|string|null> Pending request, including secret flow-binding values.
     */
    public function toSession(): array
    {
        return get_object_vars($this);
    }

    /**
     * Decode pending session data before the shared callback enforces its binding.
     *
     * @param mixed $data Serialized pending request from the server-side session.
     * @return self|null Typed pending request, or null when its shape is invalid.
     */
    public static function fromSession(mixed $data): ?self
    {
        if (!is_array($data) || !is_int($data['method'] ?? null)
            || !is_string($data['callback'] ?? null) || $data['callback'] === ''
            || !is_string($data['state'] ?? null) || $data['state'] === '' || strlen($data['state']) > self::MAX_STATE_LENGTH
            || !is_int($data['createdAt'] ?? null)
            || (isset($data['nonce']) && !is_string($data['nonce']))
            || (isset($data['pkceVerifier']) && !is_string($data['pkceVerifier']))
            || (isset($data['loginId']) && (!is_string($data['loginId']) || preg_match('/^[0-9a-f]{32}$/D', $data['loginId']) !== 1)))
            return null;

        return new self($data['method'], $data['callback'], $data['state'], $data['createdAt'],
            $data['nonce'] ?? null, $data['pkceVerifier'] ?? null, $data['loginId'] ?? null);
    }

    /**
     * Classify the returned state so the shared callback can reject invalid attempts.
     *
     * @param mixed $returnedState Untrusted callback state, including PHP array query values.
     * @param int $method Callback's configured sign-in method.
     * @param string $callback Callback's configured redirect URI.
     * @return string Safe diagnostic category. Only "valid" describes a matching live attempt.
     */
    public function classifyState(mixed $returnedState, int $method, string $callback): string
    {
        if ($returnedState === null)
            return 'missing';
        if (!is_string($returnedState) || $returnedState === '' || strlen($returnedState) > self::MAX_STATE_LENGTH
            || preg_match('/[\x00-\x1f\x7f]/', $returnedState) !== 0)
            return 'malformed';
        if ($this->method !== $method)
            return 'cross_provider';
        if ($this->callback !== $callback)
            return 'callback_mismatch';
        if ($this->createdAt > time() || time() - $this->createdAt > self::MAX_AGE_SECONDS)
            return 'expired';
        return hash_equals($this->state, $returnedState) ? 'valid' : 'mismatch';
    }
}
