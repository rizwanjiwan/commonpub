<?php


namespace rizwanjiwan\common\classes;


use League\OAuth2\Client\Provider\Google;
use League\OAuth2\Client\Token\AccessToken;

class GoogleOpenIdProvider extends Google
{
    /** @var string|null Library PKCE method; absent in production during observation-only rollout. */
    protected ?string $pkceMethod = null;

    /**
     * Keep the existing authenticated UserInfo endpoint used by consuming applications.
     *
     * @param AccessToken $token Access token issued for this backend's authorization-code exchange.
     * @return string Google endpoint providing subject, hosted domain, and verification attributes.
     */
    public function getResourceOwnerDetailsUrl(AccessToken $token):string
    {
        //override parent to use the correct endpint now that google plus has shutdown
        //https://accounts.google.com/.well-known/openid-configuration is different but we'll use what parent uses for now
        return 'https://www.googleapis.com/oauth2/v3/userinfo';
    }

    /**
     * Expose League's PKCE support for tests and a future approved activation.
     *
     * @return string|null Configured library method, or null to keep production PKCE disabled.
     */
    protected function getPkceMethod(): ?string
    {
        return $this->pkceMethod;
    }
}
