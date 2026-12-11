# commonpub
Common framework I use for running web stuff


Simply include this in your composer.json file, create an example web directory as shown in the examplewebdirectory folder, point all web requests at the index.php file and have fun!

Be sure to copy config.example to config and fill in the values you want.

See [database logging and MySQL SSL](docs/database-logging.md) for independent
logging credentials, certificate settings, file fallback, and regression test commands.

Use the [Microsoft customer-domain lookup script](docs/microsoft-domain-lookup.md)
to inspect and compare domain-to-directory mappings without changing login rules.

See [SSO authentication and rollout](docs/sso-authentication.md) for enforced
Google/Microsoft sign-in, standard config maps, and the Microsoft personal-email exception.
