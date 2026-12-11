<?php

namespace rizwanjiwan\common\interfaces;

use rizwanjiwan\common\classes\PendingOAuthLogin;
use rizwanjiwan\common\classes\SsoIdentity;
use rizwanjiwan\common\classes\SsoObservation;
use rizwanjiwan\common\classes\exceptions\AuthorizationException;

/** Provider-owned authentication contract shared by the two League provider subclasses. */
interface SsoProvider
{
    /**
     * Exchange one browser-bound code and establish the provider's required identity evidence.
     *
     * The shared callback validates state before calling this method. Implementations
     * validate their tokens, retrieve their profiles, and apply provider-specific policy.
     * Application email/domain allowlists are applied after this method returns.
     *
     * @param string $code Authorization code received at the registered callback; never logged.
     * @param PendingOAuthLogin $pending Validated, consumed attempt containing nonce and PKCE secrets.
     * @param SsoObservation $observation Safe diagnostic record updated before success or failure.
     * @return SsoIdentity Identity that satisfies this provider's configured trust policy.
     * @throws AuthorizationException When the exchange or provider-specific identity checks fail.
     */
    public function authenticate(string $code, PendingOAuthLogin $pending, SsoObservation $observation): SsoIdentity;
}
