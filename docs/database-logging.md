# Database logging and MySQL SSL

Set `DB_LOG_TABLE` to enable database logging. `LogManager` opens a separate PDO
connection using `DB_LOG_HOST`, `DB_LOG_PORT`, `DB_LOG_DATABASE`, `DB_LOG_LOGIN`,
and `DB_LOG_PASSWORD`. It does not inherit application `DB_*` credentials or SSL
settings. Both `MySqlHandler` and `LogManager::truncateLog()` use this connection
configuration. The connection character set is `utf8mb4`.

## SSL configuration

Add these optional keys to the standard Commonpub configuration file or provide
them through the existing `CONFIG_ENV=true` environment configuration:

```ini
DB_LOG_SSL_CA=storage/certs/ca-certificate.crt
DB_LOG_SSL_CERT=storage/certs/client.crt
DB_LOG_SSL_KEY=storage/certs/client.key
DB_LOG_SSL_VERIFY_SERVER_CERT=true
```

1. `DB_LOG_SSL_CA` identifies the trusted certificate authority PEM file used to
   validate the server certificate.
2. `DB_LOG_SSL_CERT` identifies the client certificate PEM file. Accounts that
   require client authentication also need `DB_LOG_SSL_KEY`.
3. `DB_LOG_SSL_KEY` identifies the client's private key PEM file.
4. `DB_LOG_SSL_VERIFY_SERVER_CERT` defaults to `true` when omitted or empty.
   Values `true` and `false` are case-insensitive; other nonempty values are
   rejected. Setting it to `false` disables verification of the server certificate.
   It does not remove the server's client-certificate requirements.

Paths starting with `/` are used unchanged. Relative paths start at the application
root, five directories above `vendor/rizwanjiwan/commonpub/src/classes`. For example,
the CA above resolves to `/home/woohoo/apps/clientportal/storage/certs/ca-certificate.crt`
on a host with that application root and `/app/storage/certs/ca-certificate.crt`
when the application is installed at `/app`.

The working directory, a custom `Config::init()` file and environment-only
configuration do not move the root. If a relative path previously depended on
the working directory, update it to start at the application root or use an
absolute path. This rule applies only to the three logging SSL files.
`TMP_DIR` and `LOG_FILE` keep their existing path conventions.

A missing or unreadable configured file fails before PDO connects. Commonpub
does not retry a failed SSL connection without SSL options. PEM files must
be readable by that PHP process. Do not put certificate contents into these keys.
Missing or empty certificate settings are ignored. With all four SSL settings
absent or empty, PDO receives no SSL options, preserving existing connections.
The verification setting controls verification; supply certificate settings to
configure SSL rather than relying on that boolean alone to enable encryption.

SSL options are passed when constructing PDO. Commonpub uses `Pdo\Mysql` constants
on PHP 8.4 and newer, with the older PDO constants on PHP 8.3. This avoids the
driver-constant deprecations introduced in PHP 8.5. The verification option requires
the mysqlnd PDO MySQL driver. No additional library is needed.

The configured host must match the server certificate when verification is enabled.
For example, use the DNS name covered by the certificate. To match an existing
deployment that deliberately disables verification, set:

```ini
DB_LOG_SSL_VERIFY_SERVER_CERT=false
```

## Failures and retention

Keep `LOG_FILE` configured even when using database logging. If initial database
or SSL connection setup fails, `createLogger()` installs the existing rotating
file handler and writes `DB Logger failed:`. Diagnostics contain the exception
class/code, the MySQL driver error number when available, which certificate
settings are configured, and whether server verification is enabled. Invalid SSL
configuration reports the affected setting. Diagnostics omit passwords,
certificate contents, certificate paths, and raw driver messages.

This fallback covers logger creation. The existing handler's later write behavior
is unchanged. `truncateLog()` continues to propagate connection/deletion failures
to its caller. It deletes records older than the requested number of days, with
a seven-day minimum, using the same optional SSL configuration.

MySQL error 1045 alone does not establish whether an account requires SSL, has
incorrect credentials, or lacks an applicable host grant. Adding these settings
enables SSL support; production account requirements must be checked separately.

## Regression tests

Run the existing suite plus server-free SSL configuration/fallback tests:

```sh
composer test
```

The SSL integration runner requires Docker, Bash, OpenSSL, and ripgrep. The local
variant also requires PHP with `pdo_mysql`. Install the repository's existing
Composer dependencies first. The runner creates a new disposable MySQL 8.4 server
with a random container/network name, a loopback-only published port, dedicated
fixture accounts/database, and freshly generated synthetic certificates. It
reads no application configuration, production credentials, or production
certificates. Its exit handler removes that run's container, anonymous volume,
network, certificates, and log files. Container images remain available for reuse.

```sh
# Use the installed PHP interpreter, including PHP 8.6.
composer test:db-logger

# Build small PHP test images to exercise both constant implementations.
composer test:db-logger:php83
composer test:db-logger:php85
```

The integration checks write/read a real `MySqlHandler` record, inspect that
handler's session `Ssl_cipher` with both absolute and relative paths, and verify `utf8mb4`. They exercise a `REQUIRE X509`
account, retention cleanup, the seven-day minimum, connections with absent/empty
SSL settings, default and explicit server verification, explicit `false`, and
file fallback after rejected SSL connections. Rejection cases include missing
client credentials, untrusted client/server certificates, and a mismatched server
hostname. Tests also ensure fallback diagnostics do not contain fixture secrets.
Unexpected PHP warnings and deprecations fail the checks. The test handler captures
expected PDO/OpenSSL warnings during rejected TLS handshakes, allowing PDO's normal
connection exception to exercise the file fallback.
