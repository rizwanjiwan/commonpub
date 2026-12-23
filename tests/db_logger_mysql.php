<?php

declare(strict_types=1);

/**
 * Exercise real MySqlHandler writes, encrypted sessions, and retention cleanup.
 * Run only through run-db-logger-mysql.sh, which owns the disposable database,
 * test accounts, and synthetic certificates. No consumer configuration is read.
 */

use Monolog\Logger;
use Monolog\Handler\RotatingFileHandler;
use rizwanjiwan\common\classes\Config;
use rizwanjiwan\common\classes\LogManager;
use rizwanjiwan\common\classes\monolog\MySqlHandler;

require_once dirname(__DIR__).'/vendor/autoload.php';

/**
 * Require an integration result without exposing certificate or password data.
 *
 * @param bool $condition Required behavior.
 * @param string $message Safe failure explanation.
 * @return void
 * @throws RuntimeException When an integration assertion fails.
 */
function requireDbLoggerMysql(bool $condition, string $message): void
{
    if(!$condition)
        throw new RuntimeException($message);
}

/**
 * Capture expected TLS warnings and let PDO throw its normal connection exception.
 *
 * @param int $severity PHP diagnostic severity.
 * @param string $message Diagnostic text.
 * @param string $file Diagnostic source file.
 * @param int $line Diagnostic source line.
 * @return bool True to acknowledge an expected PDO/OpenSSL warning during a rejected handshake.
 * @throws Error For any other warning or deprecation, bypassing logger fallback.
 */
function handleDbLoggerMysqlWarning(int $severity, string $message, string $file, int $line): bool
{
    if($severity===E_WARNING && str_contains($message, 'PDO::__construct()')
        && (str_contains($message, 'SSL') || str_contains($message, 'certificate')))
        return true;
    throw new Error($message.' in '.$file.':'.$line);
}

/**
 * Replace cached configuration with a synthetic fixture and release its logger.
 *
 * @param array<string, string> $settings Complete synthetic Commonpub configuration map.
 * @return void
 */
function configureDbLoggerMysql(array $settings): void
{
    $property=new ReflectionProperty(LogManager::class, 'baseLogger');
    $previous=$property->getValue();
    if($previous!==null)
        $previous->close();
    $property->setValue(null, null);
    (new ReflectionProperty(Config::class, 'envVars'))->setValue(null, $settings);
}

/**
 * Inspect the connection actually owned by the database handler.
 *
 * @param Logger $logger Logger whose handlers must include MySqlHandler.
 * @return PDO Handler connection, allowing session-specific encryption checks.
 * @throws RuntimeException When logger creation unexpectedly fell back to a file.
 */
function getDbLoggerMysqlConnection(Logger $logger): PDO
{
    foreach($logger->getHandlers() as $handler)
    {
        if($handler instanceof MySqlHandler)
            return (new ReflectionProperty(MySqlHandler::class, 'pdo'))->getValue($handler);
    }
    throw new RuntimeException('The logger did not attach MySqlHandler.');
}

set_error_handler('handleDbLoggerMysqlWarning');
$root=sys_get_temp_dir().'/commonpub-db-logger-mysql-'.bin2hex(random_bytes(8));
requireDbLoggerMysql(mkdir($root, 0700), 'Unable to create the integration log directory.');
require_once __DIR__.'/db_logger_application.php';
installDbLoggerConfig($root);
$workingDirectory=getcwd();
$configProperty=new ReflectionProperty(Config::class, 'envVars');
$loggerProperty=new ReflectionProperty(LogManager::class, 'baseLogger');
$originalConfig=$configProperty->getValue();
$originalLogger=$loggerProperty->getValue();

try
{
    requireDbLoggerMysql(getenv('COMMONPUB_LOGGER_TEST_ISOLATED')==='true',
        'Run this check through tests/run-db-logger-mysql.sh.');
    $host=getenv('COMMONPUB_LOGGER_TEST_HOST');
    $port=getenv('COMMONPUB_LOGGER_TEST_PORT');
    $certificates=getenv('COMMONPUB_LOGGER_TEST_CERTS');
    requireDbLoggerMysql(is_string($host) && is_string($port) && is_string($certificates),
        'The isolated test runner did not supply its database endpoint and certificates.');
    $directory=dirname((new ReflectionClass(LogManager::class))->getFileName());
    $relativeRoot='/'.str_repeat('../', count(explode('/', trim($directory, '/')))).ltrim($root, '/');
    $base=[
        'DB_LOG_HOST'=>$host,
        'DB_LOG_PORT'=>$port,
        'DB_LOG_DATABASE'=>'commonpub_logger_test',
        'DB_LOG_LOGIN'=>'logger_tls',
        'DB_LOG_PASSWORD'=>'synthetic-logger-password',
        'DB_LOG_TABLE'=>'logger_records',
        'LOG_LEV'=>'debug',
        'LOG_FILE'=>$relativeRoot.'/fallback',
        // Deliberately unusable application credentials prove that logging uses DB_LOG_*.
        'DB_HOST'=>'application-database.invalid',
        'DB_LOGIN'=>'application-user',
        'DB_PASSWORD'=>'application-secret-must-not-appear',
        'DB_DATABASE'=>'application-database',
    ];
    $ssl=[
        'DB_LOG_SSL_CA'=>$certificates.'/ca.pem',
        'DB_LOG_SSL_CERT'=>$certificates.'/client-cert.pem',
        'DB_LOG_SSL_KEY'=>$certificates.'/client-key.pem',
    ];

    // Omitted verification must validate the server and still authenticate with REQUIRE X509.
    configureDbLoggerMysql(array_merge($base, $ssl));
    $logger=LogManager::createLogger('ssl-integration');
    $pdo=getDbLoggerMysqlConnection($logger);
    $cipher=$pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM)[1];
    requireDbLoggerMysql($cipher!=='', 'MySqlHandler did not negotiate encryption.');
    $charset=$pdo->query('SELECT @@character_set_client, @@character_set_connection, @@character_set_results')->fetch(PDO::FETCH_NUM);
    requireDbLoggerMysql($charset===['utf8mb4', 'utf8mb4', 'utf8mb4'], 'The logging session is not using utf8mb4.');
    $message='Synthetic SSL log entry 🧪';
    $logger->info($message);
    $record=$pdo->query('SELECT channel, level, message, uid, class, `function`, line FROM logger_records')->fetch(PDO::FETCH_ASSOC);
    requireDbLoggerMysql($record['message']===$message && $record['channel']==='ssl-integration'
        && (int)$record['level']===200 && $record['uid']!=='', 'MySqlHandler did not save the real log record and processor fields.');

    // Use a different working directory for setup and retention, as a long-lived
    // worker can change directories after creating its first logger.
    symlink($certificates, $root.'/certs');
    $relativeSsl=[
        'DB_LOG_SSL_CA'=>'certs/ca.pem',
        'DB_LOG_SSL_CERT'=>'certs/client-cert.pem',
        'DB_LOG_SSL_KEY'=>'certs/client-key.pem',
    ];
    chdir($root.'/vendor');
    configureDbLoggerMysql(array_merge($base, $relativeSsl, ['DB_LOG_SSL_VERIFY_SERVER_CERT'=>'']));
    $relativeLogger=LogManager::createLogger('relative-ssl');
    $relativePdo=getDbLoggerMysqlConnection($relativeLogger);
    $relativeCipher=$relativePdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchColumn(1);
    requireDbLoggerMysql(is_string($relativeCipher) && $relativeCipher!=='', 'Relative files did not negotiate SSL.');
    $relativeLogger->info('Synthetic relative SSL record');
    chdir($workingDirectory);

    $insert=$pdo->prepare('INSERT INTO logger_records (message, time) VALUES (?, ?)');
    $insert->execute(['expired-fixture', date('Y-m-d H:i:s', strtotime('-40 days'))]);
    $insert->execute(['recent-fixture', date('Y-m-d H:i:s', strtotime('-2 days'))]);
    LogManager::truncateLog(30);
    $messages=$pdo->query('SELECT message FROM logger_records')->fetchAll(PDO::FETCH_COLUMN);
    requireDbLoggerMysql(!in_array('expired-fixture', $messages, true) && in_array('recent-fixture', $messages, true)
        && in_array($message, $messages, true), 'SSL retention cleanup deleted recent rows or retained expired rows.');
    $insert->execute(['minimum-retained', date('Y-m-d H:i:s', strtotime('-6 days'))]);
    $insert->execute(['minimum-expired', date('Y-m-d H:i:s', strtotime('-8 days'))]);
    LogManager::truncateLog(1);
    $messages=$pdo->query('SELECT message FROM logger_records')->fetchAll(PDO::FETCH_COLUMN);
    requireDbLoggerMysql(in_array('minimum-retained', $messages, true) && !in_array('minimum-expired', $messages, true),
        'Retention cleanup did not preserve the seven-day minimum.');

    // Plain and empty optional settings preserve existing non-SSL PDO connections.
    foreach([[], ['DB_LOG_SSL_CA'=>'', 'DB_LOG_SSL_CERT'=>'', 'DB_LOG_SSL_KEY'=>'', 'DB_LOG_SSL_VERIFY_SERVER_CERT'=>'']] as $optional)
    {
        configureDbLoggerMysql(array_merge($base, ['DB_LOG_LOGIN'=>'logger_plain'], $optional));
        $plainLogger=LogManager::createLogger('plain-integration');
        $plain=getDbLoggerMysqlConnection($plainLogger);
        requireDbLoggerMysql($plain->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM)[1]==='',
            'Absent SSL settings unexpectedly enabled encryption.');
        $plainLogger->info('Synthetic plaintext fixture');
        requireDbLoggerMysql((int)$plain->query("SELECT COUNT(*) FROM logger_records WHERE message='Synthetic plaintext fixture'")->fetchColumn()>0,
            'A connection without SSL settings could not write a record.');
    }

    // This certificate is trusted but names another host, so only explicit false permits it.
    configureDbLoggerMysql(array_merge($base, $ssl, ['DB_LOG_HOST'=>getenv('COMMONPUB_LOGGER_TEST_MISMATCH_HOST'), 'DB_LOG_SSL_VERIFY_SERVER_CERT'=>'FaLsE']));
    $unverifiedLogger=LogManager::createLogger('unverified-integration');
    $unverified=getDbLoggerMysqlConnection($unverifiedLogger);
    requireDbLoggerMysql($unverified->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM)[1]!=='',
        'Explicit false did not preserve encryption while disabling server verification.');
    $unverifiedLogger->info('Synthetic verification-disabled fixture');

    // Negative handshakes may emit PDO/OpenSSL warnings before PDOException. The
    // named handler acknowledges those warnings, preserving PDO's actual failure path.
    $failures=[
        // This account permits plaintext. A retry without SSL would incorrectly succeed.
        'relative-wrong-ca'=>array_merge($base, $relativeSsl, [
            'DB_LOG_LOGIN'=>'logger_plain', 'DB_LOG_SSL_CA'=>'certs/untrusted-ca.pem',
        ]),
        'relative-empty-verification'=>array_merge($base, $relativeSsl, [
            'DB_LOG_HOST'=>getenv('COMMONPUB_LOGGER_TEST_MISMATCH_HOST'), 'DB_LOG_SSL_VERIFY_SERVER_CERT'=>'',
        ]),
        'missing-client'=>array_merge($base, ['DB_LOG_SSL_CA'=>$ssl['DB_LOG_SSL_CA']]),
        'no-ssl'=> $base,
        'wrong-host-default'=>array_merge($base, $ssl, ['DB_LOG_HOST'=>getenv('COMMONPUB_LOGGER_TEST_MISMATCH_HOST')]),
        'wrong-host-true'=>array_merge($base, $ssl, ['DB_LOG_HOST'=>getenv('COMMONPUB_LOGGER_TEST_MISMATCH_HOST'), 'DB_LOG_SSL_VERIFY_SERVER_CERT'=>'TrUe']),
        'wrong-ca'=>array_merge($base, $ssl, ['DB_LOG_SSL_CA'=>$certificates.'/untrusted-ca.pem']),
        'untrusted-client'=>array_merge($base, $ssl, ['DB_LOG_SSL_CERT'=>$certificates.'/untrusted-client-cert.pem', 'DB_LOG_SSL_KEY'=>$certificates.'/untrusted-client-key.pem']),
    ];
    foreach($failures as $name=>$settings)
    {
        $settings['LOG_FILE']=$relativeRoot.'/'.$name;
        configureDbLoggerMysql($settings);
        $fallback=LogManager::createLogger('failed-ssl-integration');
        $fileHandler=false;
        foreach($fallback->getHandlers() as $handler)
        {
            if($handler instanceof RotatingFileHandler)
                $fileHandler=true;
            requireDbLoggerMysql(!$handler instanceof MySqlHandler, $name.' unexpectedly connected to MySQL.');
        }
        requireDbLoggerMysql($fileHandler, $name.' did not activate the file handler.');
        $fallback->info('Synthetic fallback record');
        $fallback->close();
        $files=glob($root.'/'.$name.'-*');
        requireDbLoggerMysql(count($files)===1, $name.' did not create a fallback log.');
        $output=file_get_contents($files[0]);
        requireDbLoggerMysql(str_contains($output, 'DB Logger failed: PDOException') && str_contains($output, 'Synthetic fallback record'),
            $name.' lost the failure diagnostic or subsequent file record.');
        requireDbLoggerMysql(!str_contains($output, $base['DB_LOG_PASSWORD']) && !str_contains($output, $base['DB_PASSWORD'])
            && !str_contains($output, 'BEGIN CERTIFICATE') && !str_contains($output, 'PRIVATE KEY') && !str_contains($output, $certificates)
            && !str_contains($output, 'certs/'),
            $name.' exposed credentials or certificate data in fallback diagnostics.');
        // Verify the maintenance path also fails rather than ignoring its SSL options.
        $rejected=false;
        try
        {
            LogManager::truncateLog();
        }
        catch(PDOException $e)
        {
            $rejected=true;
        }
        requireDbLoggerMysql($rejected, $name.' retention cleanup ignored invalid SSL credentials.');
    }
    echo 'Database logger MySQL SSL checks passed on PHP '.PHP_VERSION.' (cipher '.$cipher.").\n";
}
finally
{
    $current=$loggerProperty->getValue();
    if($current!==null)
        $current->close();
    $loggerProperty->setValue(null, $originalLogger);
    $configProperty->setValue(null, $originalConfig);
    chdir($workingDirectory);
    removeDbLoggerConfig($root);
    foreach(glob($root.'/*') as $file)
        unlink($file);
    rmdir($root);
    restore_error_handler();
}
