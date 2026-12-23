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
require_once __DIR__.'/db_logger_application.php';
installDbLoggerConfig($root);
$workingDirectory=getcwd();
$configProperty=new ReflectionProperty(Config::class, 'envVars');
$loggerProperty=new ReflectionProperty(LogManager::class, 'baseLogger');
$originalConfig=$configProperty->getValue();
$originalLogger=$loggerProperty->getValue();

try
{
    $directory=dirname((new ReflectionClass(LogManager::class))->getFileName());
    $relativeRoot='/'.str_repeat('../', count(explode('/', trim($directory, '/')))).ltrim($root, '/');
    // Exercise real initialization before injecting individual failure cases.
    // The environment value must lose to either file until the file is absent.
    $configPath=new ReflectionProperty(Config::class, 'path');
    $previousEnv=getenv('CONFIG_ENV');
    $previousCa=getenv('DB_LOG_SSL_CA');
    putenv('CONFIG_ENV=true');
    putenv('DB_LOG_SSL_CA=storage/environment.pem');
    file_put_contents($root.'/config', "DB_LOG_SSL_CA=storage/default.pem\n");
    file_put_contents($root.'/vendor/custom.config', "DB_LOG_SSL_CA=storage/custom.pem\n");
    try
    {
        foreach(['default', 'custom', 'environment'] as $mode)
        {
            $configProperty->setValue(null, null);
            $configPath->setValue(null, null);
            if($mode==='environment')
                unlink($root.'/config');
            if($mode==='custom')
                Config::init('/../../../../custom.config');

            // A later default initialization must preserve the first selection.
            Config::init();
            $path='storage/'.$mode.'.pem';
            requireDbLoggerConfiguration(Config::get('DB_LOG_SSL_CA')===$path, 'Unexpected SSL config source: '.$mode);
            $absolute=realpath($root).'/'.$path;
            foreach([$root.'/vendor', $workingDirectory] as $cwd)
            {
                chdir($cwd);
                requireDbLoggerConfiguration(Config::resolveApplicationPath($path)===$absolute
                    && Config::resolveApplicationPath($absolute)===$absolute, 'SSL path changed with the working directory.');
            }
        }
    }
    finally
    {
        putenv($previousEnv===false ? 'CONFIG_ENV' : 'CONFIG_ENV='.$previousEnv);
        putenv($previousCa===false ? 'DB_LOG_SSL_CA' : 'DB_LOG_SSL_CA='.$previousCa);
        $configPath->setValue(null, null);
        unlink($root.'/vendor/custom.config');
    }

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
        'relative-ca'=>['DB_LOG_SSL_CA'=>'missing-ca.pem'],
        'relative-cert'=>['DB_LOG_SSL_CERT'=>'missing-client-cert.pem'],
        'relative-key'=>['DB_LOG_SSL_KEY'=>'missing-client-key.pem'],
        'directory'=>['DB_LOG_SSL_CA'=>'vendor'],
        'verification'=>['DB_LOG_SSL_VERIFY_SERVER_CERT'=>'invalid-secret-setting'],
    ];
    // Privileged test users can still read mode 0000. Never claim a permission
    // failure in that case. The directory case always tests a non-file path.
    file_put_contents($root.'/unreadable.pem', 'synthetic-private-material');
    chmod($root.'/unreadable.pem', 0000);
    if(!is_readable($root.'/unreadable.pem'))
        $cases['unreadable']=['DB_LOG_SSL_KEY'=>'unreadable.pem'];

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
            && !str_contains($output, 'invalid-secret-setting') && !str_contains($output, $root)
            && !str_contains($output, '.pem') && !str_contains($output, 'synthetic-private-material'),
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
    chdir($workingDirectory);
    removeDbLoggerConfig($root);
    foreach(glob($root.'/*') as $file)
        unlink($file);
    rmdir($root);
    restore_error_handler();
}
