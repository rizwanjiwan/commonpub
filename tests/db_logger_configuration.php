<?php

declare(strict_types=1);

/**
 * Check SSL configuration failures and file fallback without a database server.
 * All configuration and log output belong to temporary synthetic fixtures.
 */

use Monolog\Handler\RotatingFileHandler;
use rizwanjiwan\common\classes\Config;
use rizwanjiwan\common\classes\LogManager;

require_once dirname(__DIR__).'/vendor/autoload.php';

/**
 * Require a logger configuration result without printing fixture secrets.
 *
 * @param bool $condition Required behavior.
 * @param string $message Safe failure explanation.
 * @return void
 * @throws RuntimeException When a regression check fails.
 */
function requireDbLoggerConfiguration(bool $condition, string $message): void
{
    if(!$condition)
        throw new RuntimeException($message);
}

/**
 * Turn every PHP warning and deprecation into a test failure.
 *
 * @param int $severity PHP error level.
 * @param string $message PHP diagnostic.
 * @param string $file Source file producing the diagnostic.
 * @param int $line Source line producing the diagnostic.
 * @return never
 * @throws ErrorException For every reported PHP diagnostic, including suppressed errors.
 */
function failDbLoggerConfigurationWarning(int $severity, string $message, string $file, int $line): never
{
    throw new ErrorException($message, 0, $severity, $file, $line);
}

set_error_handler('failDbLoggerConfigurationWarning');
$root=sys_get_temp_dir().'/commonpub-db-logger-config-'.bin2hex(random_bytes(8));
requireDbLoggerConfiguration(mkdir($root, 0700), 'Unable to create the logger fixture directory.');
$configProperty=new ReflectionProperty(Config::class, 'envVars');
$loggerProperty=new ReflectionProperty(LogManager::class, 'baseLogger');
$originalConfig=$configProperty->getValue();
$originalLogger=$loggerProperty->getValue();

try
{
    $directory=dirname((new ReflectionClass(LogManager::class))->getFileName());
    $relativeRoot='/'.str_repeat('../', count(explode('/', trim($directory, '/')))).ltrim($root, '/');
    $settings=[
        'DB_LOG_TABLE'=>'synthetic_logs',
        'DB_LOG_HOST'=>'127.0.0.1',
        'DB_LOG_PORT'=>'1',
        'DB_LOG_DATABASE'=>'synthetic_logs',
        'DB_LOG_LOGIN'=>'synthetic_user',
        'DB_LOG_PASSWORD'=>'synthetic-password-must-not-appear',
        'LOG_LEV'=>'debug',
    ];
    $cases=[
        'ca'=>['DB_LOG_SSL_CA'=>$root.'/missing-ca.pem'],
        'cert'=>['DB_LOG_SSL_CERT'=>$root.'/missing-client-cert.pem'],
        'key'=>['DB_LOG_SSL_KEY'=>$root.'/missing-client-key.pem'],
        'verification'=>['DB_LOG_SSL_VERIFY_SERVER_CERT'=>'invalid-secret-setting'],
    ];
    foreach($cases as $name=>$case)
    {
        $configProperty->setValue(null, array_merge($settings, $case, ['LOG_FILE'=>$relativeRoot.'/'.$name]));
        $loggerProperty->setValue(null, null);
        $logger=LogManager::createLogger('ssl-fallback');
        $hasFileHandler=false;
        foreach($logger->getHandlers() as $handler)
        {
            if($handler instanceof RotatingFileHandler)
                $hasFileHandler=true;
        }
        requireDbLoggerConfiguration($hasFileHandler, 'SSL setup failure did not activate file logging.');
        $logger->info('File logging still works after SSL configuration failure.');
        $logger->close();
        $files=glob($root.'/'.$name.'-*');
        requireDbLoggerConfiguration(count($files)===1, 'Fallback did not write exactly one fixture log file.');
        $output=file_get_contents($files[0]);
        requireDbLoggerConfiguration(str_contains($output, 'DB Logger failed: InvalidArgumentException'),
            'Fallback did not identify the configuration failure.');
        requireDbLoggerConfiguration(str_contains($output, 'DB_LOG_SSL_') && str_contains($output, 'File logging still works'),
            'Fallback omitted useful SSL diagnostics or the subsequent record.');
        requireDbLoggerConfiguration(!str_contains($output, $settings['DB_LOG_PASSWORD'])
            && !str_contains($output, 'invalid-secret-setting') && !str_contains($output, $root),
            'Fallback exposed a password, raw setting, or certificate path.');
    }

    // Maintenance callers retain the original exception boundary instead of silently logging to a file.
    $rejected=false;
    try
    {
        LogManager::truncateLog();
    }
    catch(InvalidArgumentException $e)
    {
        $rejected=true;
    }
    requireDbLoggerConfiguration($rejected, 'Retention cleanup swallowed an SSL configuration failure.');
    echo "Database logger configuration checks passed.\n";
}
finally
{
    $loggerProperty->setValue(null, $originalLogger);
    $configProperty->setValue(null, $originalConfig);
    foreach(glob($root.'/*') as $file)
        unlink($file);
    rmdir($root);
    restore_error_handler();
}
