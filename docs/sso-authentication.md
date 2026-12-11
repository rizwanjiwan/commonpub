# SSO authentication and rollout

New Google and Microsoft sign-ins enforce state, S256 PKCE, ID-token signature,
issuer, client audience, expiry and nonce checks. The providers own their
identity lookup, token rules, organization rules and diagnostic calculations.
The shared authentication trait owns the browser session and the existing
application allowlist decision.

## Standard application configuration

Continue using your normal application `config` file, or the existing
`CONFIG_ENV=true` environment mechanism. The new settings are also documented in
`config.example`. No separate authentication JSON file is loaded.

For a service that accepts Microsoft work accounts from mydomain.com:

```ini
AUTH_ALLOWED_DOMAINS=mydomain.com
AUTH_MS_DOMAIN_TENANTS={"mydomain.com":"oifdj98-fdaokj-..."}
AUTH_MS_ALLOW_PERSONAL_ACCOUNTS=false
```

`AUTH_MS_DOMAIN_TENANTS` is a JSON object on one line. `Config::getMap()` reads it
as an associative PHP array, with each email domain mapped to its own approved
tenant ID. For example, two customers require two key/value pairs:

```ini
AUTH_MS_DOMAIN_TENANTS={"customer-a.example":"11111111-2222-3333-4444-555555555555","customer-b.example":"22222222-3333-4444-5555-666666666666"}
```

Do not wrap the whole JSON value in additional quotes in the line-based config.
A missing map is different from malformed JSON. Restricted work-account sign-ins
require a mapping for the selected email domain. Invalid configuration rejects
the sign-in rather than silently switching to unrestricted behavior. Conflicting
case variants, invalid GUIDs and the shared personal-account tenant are rejected.

Use the [domain lookup command](microsoft-domain-lookup.md) to review the
organizations. Copy approved pairs into the standard config. A changed discovery
result never automatically replaces a configured mapping.

`AUTH_ALLOWED_USERS` retains precedence over `AUTH_ALLOWED_DOMAINS`. For an
email-restricted Microsoft service, include a mapping for every work-email domain
represented in the email allowlist.

With neither allowlist configured, an unrestricted service accepts Microsoft work
accounts only when public Microsoft discovery confirms that the selected email
domain belongs to the validated tenant. A configured mapping takes precedence
over discovery for that domain. The map itself is not an additional allowlist
on an otherwise unrestricted service.

## Google

Google returns a signed ID token for `openid profile email`, which are the
existing Google provider scopes. UserInfo supplies display details only after its
subject matches the validated token. The identity email comes from that token.

| Account | Required email evidence |
| --- | --- |
| Gmail | A valid Google token with a verified `@gmail.com` address; no hosted domain is required. |
| Workspace | A valid Google token with verified email and a hosted domain. |
| External address without a hosted domain | Rejected because Google does not establish current ownership of that external mailbox. |

For a Workspace domain-restricted service, both the email suffix and hosted domain
must be permitted. A Workspace alias domain with a different primary hosted
domain needs both represented in the domain list. For a Gmail domain restriction,
`AUTH_ALLOWED_DOMAINS=gmail.com` is supported without a hosted domain. An
email-specific allowlist still takes precedence.

An unrestricted Google service accepts Gmail and Workspace addresses. A Google
account created with an external Hotmail/Yahoo/custom address without a hosted
domain does not receive the Microsoft personal-account exception.

Google documents this distinction in its
[email verification guidance](https://developers.google.com/identity/gsi/web/guides/verify-google-id-token).

## Microsoft work accounts

A work-account sign-in requires a valid Microsoft token, a matching Graph object
ID, the correct domain-to-tenant relationship, and the existing application
email/domain authorization. A `Member` classification follows the normal path.
An explicit `Guest` or an unexpected classification string is rejected.

If Graph omits classification or returns null, the provider permits a limited
fallback. Graph's UPN must exactly match the accepted email, ignoring case, and
must contain no guest-style `#EXT#` marker. If the validated ID token contains an
`idp` claim, it must identify this same tenant through its v2 issuer URI or legacy
`https://sts.windows.net/TENANT_ID/` URI. An omitted `idp` uses the validated issuer;
an explicitly null, malformed or external identity provider is rejected.

The fallback still requires every token, Graph ID, tenant and application
allowlist check. Its log retains `account_type=null` and adds
`microsoft_work_account_policy=missing_classification_accepted`, plus the signed
`microsoft_identity_provider` value when present. This policy field records the
provider's classification decision; `legacy_authorization` separately records the
application allowlist result. Rejected fallbacks record their UPN, identity-provider
or organization stage. No additional configuration is required.

The customer organization is trusted to assign the email to the accepted work account.
This is organization attestation, not a separate proof that the person can open a
mailbox. Graph `mail` remains the preferred address, with the existing
`userPrincipalName` fallback.

The provider now requests `id,displayName,mail,userPrincipalName,userType` in one
Graph `/me` request, using the existing delegated `User.Read` permission.
Graph access tokens remain opaque; they are never decoded as application
identity tokens.

## Microsoft personal accounts

Enable the temporary email trust policy only in the service that needs it:

```ini
AUTH_MS_ALLOW_PERSONAL_ACCOUNTS=true
```

The default is false. A valid personal-account ID token must identify Microsoft's
shared personal tenant. Email suffixes do not select this exception.

With this setting enabled, the existing Graph `mail` / UPN address is accepted
as claimed email, subject to the same application allowlists. State, PKCE,
signature, issuer, audience, expiry and nonce remain required. No email challenge
is sent.

The audit labels this decision explicitly:

```json
{
  "enforcement": "enforced_with_personal_email_exception",
  "email_assurance": "microsoft_personal_claimed_email"
}
```

The Microsoft provider requests optional signed email evidence and records what
is actually returned: token email, Graph email, UPN, verified primary/secondary
emails, exact case-insensitive matches to the accepted address, and `xms_edov`.
Absent, false, mismatching and malformed claims are distinguished. Claim
availability is not assumed. Domain-owner verification is not mailbox proof, and
none of this optional evidence changes the temporary personal-email policy.

A GUID-shaped token object ID and a short Graph personal ID are logged separately.
`personal_id_format_difference` reports the observed matching suffix format;
`not_comparable` reports other differences. Neither is promoted to a verified
Graph/token identity match.

See Microsoft's [optional claims reference](https://learn.microsoft.com/en-us/entra/identity-platform/optional-claims-reference).

## Diagnostics and failures

Version-two `SSO observation:` messages retain the existing searchable fields and
add enforcement mode, email assurance, independent request/login IDs, existing
authenticated-session presence, expected tenant and personal-email evidence.
Microsoft token errors retain bounded numeric error codes and valid UUID trace
and correlation IDs. Raw error bodies and descriptions are discarded.

A repeated matching callback is rejected before another code exchange and is
logged as `state_validation=replayed`, including the same independent login ID
when the session still contains it. A previously accepted identity is preserved.
The existing callback exception boundary is retained; applications keep their
own error presentation and redirects.

Tokens, codes, state, nonce, PKCE verifier, client secrets and session cookies are
never logged. Transport/parse failures in required checks reject new sign-ins.
Optional evidence and audit-storage failures cannot reverse an otherwise
accepted personal sign-in.

Public signing metadata is cached for up to five minutes within each provider instance. Unknown signing
key IDs cause one refresh of the fixed HTTPS key endpoint. Requests use TLS
verification, fixed provider hosts, disabled redirects and bounded timeouts.

## Deployment checklist

1. Add the reviewed work-domain mappings to each relevant application's standard
   config. Enable personal-account email trust only on services that need it.
2. Check work-account policy results during rollout. Accounts with
   `account_type=null` can pass the limited UPN/identity-provider fallback above.
   Confirm the new logs show its outcome and the final application authorization
   decision.
3. Update the commonpub Composer dependency and deploy through your normal process.
   Consuming PHP controllers/routes need no changes.
4. Start fresh sign-ins for Workspace, Gmail, an approved work account and the
   enabled personal account. Confirm the expected assurance and authorization logs.
   An in-progress login created by the previous deployment needs restarting.
5. Confirm an unapproved domain/account is rejected and the app's normal error
   presentation behaves as expected.

Existing authenticated sessions keep their twelve-hour lifetime and existing
restoration behavior. They are not retroactively rechecked by this upgrade.
Database login, development bypass and application role helpers remain unchanged.

No additional Google API permission or Microsoft directory-wide permission is
required for the core flow. Existing OAuth credentials, registered Web redirect
URIs and Microsoft `User.Read` remain in use. No app-registration changes have
been made by this implementation. Optional claim availability still needs a live
personal-account check; absent evidence does not block the configured exception.

Run `composer test` for compatibility, callback failures, enforced SSO,
maintenance CLI and real config-loader checks. Tests use locally signed JWTs and
real League/Graph parsers with HTTP responses mocked.
