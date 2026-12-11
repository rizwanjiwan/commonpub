<?php

declare(strict_types=1);

use rizwanjiwan\common\classes\Config;

require_once dirname(__DIR__).'/vendor/autoload.php';

/**
 * Require a configuration boundary result without printing configuration values.
 * @param bool $condition Required behavior.
 * @param string $message Safe failure explanation.
 * @return void
 * @throws RuntimeException When the standard config parser or map reader behaves incorrectly.
 */
function requireConfigMap(bool $condition, string $message): void
{
    if (!$condition)
        throw new RuntimeException($message);
}

$path = tempnam(sys_get_temp_dir(), 'commonpub-config-');
requireConfigMap($path !== false, 'Unable to create the config fixture.');
$previousConfigEnv = getenv('CONFIG_ENV');
$previousMap = getenv('AUTH_MS_DOMAIN_TENANTS');
try
{
    // Exercise the actual line-based config loader, not an alternate JSON file loader.
    file_put_contents($path, "# Standard application configuration\n\nAUTH_MS_DOMAIN_TENANTS={\"example.test\":\"11111111-2222-3333-4444-555555555555\",\"other.test\":\"22222222-3333-4444-5555-666666666666\"}\nAUTH_MS_ALLOW_PERSONAL_ACCOUNTS=true\n");
    $directory = dirname((new ReflectionClass(Config::class))->getFileName());
    $relative = '/'.str_repeat('../', count(explode('/', trim($directory, '/')))).ltrim($path, '/');
    (new ReflectionProperty(Config::class, 'envVars'))->setValue(null, null);
    (new ReflectionProperty(Config::class, 'path'))->setValue(null, null);
    Config::init($relative);
    requireConfigMap(Config::getMap('AUTH_MS_DOMAIN_TENANTS') === [
        'example.test' => '11111111-2222-3333-4444-555555555555',
        'other.test' => '22222222-3333-4444-5555-666666666666',
    ], 'Standard config did not preserve domain-to-tenant pairs.');
    requireConfigMap(Config::getBool('AUTH_MS_ALLOW_PERSONAL_ACCOUNTS') && Config::getMap('ABSENT_KEY') === false,
        'Boolean or missing-map configuration changed.');
    Config::set('AUTH_MS_DOMAIN_TENANTS', '{}');
    requireConfigMap(Config::getMap('AUTH_MS_DOMAIN_TENANTS') === [], 'Empty JSON object was not a valid empty map.');
    foreach (['[]', 'null', 'false', '42', '{"example.test":false}', '{"example.test":""}', '{"": "value"}', '{private-malformed-json'] as $input)
    {
        Config::set('AUTH_MS_DOMAIN_TENANTS', $input);
        $rejected = false;
        try
        {
            Config::getMap('AUTH_MS_DOMAIN_TENANTS');
        }
        catch (UnexpectedValueException $e)
        {
            $rejected = true;
            requireConfigMap(!str_contains($e->getMessage(), 'private-') && $e->getPrevious() === null,
                'Map failure exposed raw configuration.');
        }
        requireConfigMap($rejected, 'Malformed JSON map silently became unrestricted configuration.');
    }

    // CONFIG_ENV is the existing supported alternative to the standard line-based config file.
    putenv('CONFIG_ENV=true');
    putenv('AUTH_MS_DOMAIN_TENANTS={"environment.test":"11111111-2222-3333-4444-555555555555"}');
    (new ReflectionProperty(Config::class, 'envVars'))->setValue(null, null);
    (new ReflectionProperty(Config::class, 'path'))->setValue(null, null);
    Config::init('/missing-commonpub-fixture-config');
    requireConfigMap(Config::getMap('AUTH_MS_DOMAIN_TENANTS') === ['environment.test' => '11111111-2222-3333-4444-555555555555'],
        'Existing environment configuration did not support JSON maps.');
    echo "Standard config map checks passed.\n";
}
finally
{
    unlink($path);
    putenv($previousConfigEnv === false ? 'CONFIG_ENV' : 'CONFIG_ENV='.$previousConfigEnv);
    putenv($previousMap === false ? 'AUTH_MS_DOMAIN_TENANTS' : 'AUTH_MS_DOMAIN_TENANTS='.$previousMap);
}
