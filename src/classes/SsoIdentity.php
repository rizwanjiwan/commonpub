<?php

namespace rizwanjiwan\common\classes;

use rizwanjiwan\common\classes\exceptions\AuthorizationException;

/** Immutable provider result carrying the accepted address into application authorization. */
final class SsoIdentity
{
    public readonly string $name;
    public readonly string $email;
    public readonly string $domain;
    public readonly ?string $picture;
    public readonly int $method;

    /**
     * Normalize an authenticated identity before the existing application allowlists run.
     *
     * The provider applies the selected email trust policy. This object enforces address
     * shape and consistent normalization, including the temporary Microsoft personal policy.
     *
     * @param string $name Provider display name; an empty name falls back to the email.
     * @param string $email Complete provider address; never a display-name or comma-separated list.
     * @param string|null $picture Optional provider profile image URL.
     * @param int $method Google or Microsoft UserIdentity method.
     * @throws AuthorizationException When the email or sign-in method is invalid.
     */
    public function __construct(string $name, string $email, ?string $picture, int $method)
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || ($method !== UserIdentity::METHOD_GOOGLE && $method !== UserIdentity::METHOD_AZURE_AD))
            throw new AuthorizationException('The provider did not return a valid sign-in identity.');
        $this->email = strtolower($email);
        $this->domain = substr($this->email, strrpos($this->email, '@') + 1);
        $this->name = $name === '' ? $this->email : $name;
        $this->picture = $picture;
        $this->method = $method;
    }
}
