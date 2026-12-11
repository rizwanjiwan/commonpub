# Microsoft customer-domain lookup

Run this maintenance command from a checkout or installed copy of commonpub:

```sh
php scripts/resolve-microsoft-domains.php mydomain.com customer.example
```

The command reads Microsoft's public OpenID discovery document for each supplied
customer domain. It prints JSON mapping each canonical domain to its current
Microsoft directory ID, also called the tenant ID. It does not obtain access or
identity tokens, read customer user accounts, or change application configuration.
No credentials, administrator consent, or additional dependency is required.

For example, a single-domain lookup can produce:

```json
{
    "mydomain.com": "lkjf39fk-5d83-..."
}
```

The discovered organization still needs your approval before it becomes trusted.
Copy reviewed pairs into `AUTH_MS_DOMAIN_TENANTS` in the application's normal
config file. `Config::getMap()` reads this JSON object as an associative PHP array.
See [SSO authentication and rollout](sso-authentication.md) for the enforced
authentication policy. This command itself never changes login rules or proves
an individual mailbox's ownership.

## Save and compare reviewed mappings

1. Generate a candidate map and review the organizations with your customers:

   ```sh
   php scripts/resolve-microsoft-domains.php mydomain.com customer.example > proposed-tenants.json
   ```

2. Save your reviewed JSON separately as `approved-tenants.json` through your usual
   configuration review process. That filename is an example; the command does
   not create or approve it for you.

3. On a later check, supply the full intended domain list and compare it with that
   saved map. Write proposed output to a different file:

   ```sh
   php scripts/resolve-microsoft-domains.php --compare=approved-tenants.json mydomain.com customer.example > proposed-tenants.json
   ```

4. Review new, changed, or removed entries before updating trusted configuration.
   Do not redirect output over the same file supplied to `--compare`.

All diagnostics go to stderr; stdout contains only the proposed JSON map. Domains
are trimmed, lowercased, deduplicated, and sorted. Comparison keys are normalized
too, and conflicting case variants are rejected. Supply international domain
names in their ASCII punycode form.

| Exit code | Meaning |
| --- | --- |
| `0` | Every lookup succeeded, and a supplied comparison map is unchanged. |
| `1` | Invalid input, unreadable/malformed comparison data, or at least one failed lookup. No result JSON is emitted for lookup failures. |
| `2` | Every lookup succeeded, but the proposed map contains added, changed, or removed entries. JSON is printed for manual review. |

The input comparison file is never modified. A failing domain prevents partial
results from being presented as a complete replacement map. Supply business DNS
names, not email addresses, URLs, IP addresses, or the special `common`,
`organizations`, and `consumers` authority values.

The HTTP requests stay on `https://login.microsoftonline.com`, verify TLS, and
disable redirects. Each request has a ten-second timeout and a three-second
connect timeout. Returned issuer and key URLs must describe the same concrete
Microsoft directory. Generic issuer templates and the shared personal-account
directory are rejected as customer mappings.

## How stable are the IDs?

A tenant ID identifies a directory and does not expire or rotate like an access
token. A custom domain can move between Microsoft organizations, however. That
changes which directory you should trust for that domain. Recheck mappings when
onboarding a customer, when a customer reports an identity migration, or during
your normal configuration review. A changed mapping should prompt review, not
automatically replace an approved organization.

Keep the mapping attached to each domain. The authentication policy requires an email
at `customer-a.example` to come from the organization approved for that particular
domain. A combined list of trusted directory IDs would lose that relationship.

Microsoft documents [public OpenID discovery](https://learn.microsoft.com/en-us/entra/identity-platform/v2-protocols-oidc#fetch-the-openid-configuration-document)
and [moving custom domains between organizations](https://learn.microsoft.com/en-us/entra/identity/users/domains-manage#delete-a-custom-domain-name).

## Gmail, Outlook, and unrestricted services

This script is for customer organization domains. Do not treat `outlook.com`,
`hotmail.com`, `live.com`, or another public email provider as a customer directory.
Personal Microsoft identities are handled separately by the authentication flow;
looking up an email provider's domain does not verify an individual mailbox.

A service that permits every email/domain still needs identity and email-ownership
verification. It simply has no user/domain allowlist restriction after those
checks. In particular, Gmail does not require a Google Workspace hosted-domain
claim. A missing `hd` describes organization membership, not Gmail email ownership.
Google documents its [authoritative email cases](https://developers.google.com/identity/sign-in/web/backend-auth).

Microsoft lists `verified_primary_email` and `verified_secondary_email` among its
optional signed token claims. Their presence and exact address values must be
confirmed in the relevant sign-in flow before using them as ownership evidence.
Neither a normal Graph `mail` value nor a domain-owner flag alone is that proof.
This command introduces no email challenges or new sign-in restrictions.

## Tests

Run `composer test`. `tests/microsoft_domain_lookup.php` uses real command and
Guzzle code with mocked HTTP responses. It covers valid mappings, canonicalization,
failed and partial lookups, unexpected metadata, redirects, personal-directory
rejection, changed maps, invalid comparison files, and the actual CLI's help and
error stream behavior. Tests require no Microsoft account or credentials.
