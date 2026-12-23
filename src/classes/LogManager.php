<?php
/**
 * Abstracts away some underlying logger setup stuff etc.
 */

namespace rizwanjiwan\common\classes;

use PDO;
use PDOException;
use InvalidArgumentException;
use RuntimeException;
use rizwanjiwan\common\classes\exceptions\FileNotExistException;
use rizwanjiwan\common\classes\monolog\HtmlRowFormatter;
use rizwanjiwan\common\classes\monolog\LoggingBufferHandler;
use rizwanjiwan\common\classes\monolog\LoggingToggleHandler;
use rizwanjiwan\common\classes\monolog\MySqlHandler;
use rizwanjiwan\common\classes\monolog\StdOutHandler;
use Exception;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use Monolog\Processor\IntrospectionProcessor;
use Monolog\Processor\UidProcessor;

class LogManager
{


    /**
     * @var null|Logger
     */
    private static ?Logger $baseLogger=null;
    private static bool $loggingOn=true;

    private static bool $htmlLogging=false;
    private static bool $consoleLogging=false;


    public static function htmlLogingOn()
    {
        self::$htmlLogging=true;
    }
    public static function htmlLoggingOff()
    {
        self::$htmlLogging=false;
    }

    public static function consoleLogingOn()
    {
        self::$consoleLogging=true;
    }
    public static function consoleLoggingOff()
    {
        self::$consoleLogging=false;
    }
    /**
     * Create a named logger, falling back to the configured file on database setup failure.
     *
     * Database diagnostics identify the exception and enabled SSL settings without
     * writing credentials, certificate contents, or raw driver messages to the log.
     *
     * @param null|string $name provide a name if you want to be able to have more robust sectioning in logging
     * @return Logger the logger you can use all nice and ready to go
     * @throws Exception When the fallback file logger cannot be configured or written.
     */
    public static function createLogger($name=null):Logger
    {
        if(self::$baseLogger===null)
        {
            //self::debug('creating base logger');
            try
            {
                //create the base
                if(Config::get('DB_LOG_TABLE'))
                    self::createDbLogger();
                else
                    self::createFileLogger();
            }catch(Exception $e)
            {
                self::createFileLogger();
                $failure='DB Logger failed: '.$e::class.' (code '.$e->getCode().')';
                if($e instanceof PDOException && isset($e->errorInfo[1]))
                    $failure.='; MySQL error '.$e->errorInfo[1];
                // These configuration errors contain setting names, never their values.
                if($e instanceof InvalidArgumentException)
                    $failure.='; '.$e->getMessage();
                foreach(['DB_LOG_SSL_CA', 'DB_LOG_SSL_CERT', 'DB_LOG_SSL_KEY'] as $setting)
                    $failure.='; '.$setting.'='.(Config::get($setting) ? 'configured' : 'absent');
                $failure.='; server verification='.(strcasecmp((string)Config::get('DB_LOG_SSL_VERIFY_SERVER_CERT'), 'false')===0 ? 'disabled' : 'enabled');
                self::$baseLogger->critical($failure);
            }

        }
        if($name===null)//just base loger
            return self::$baseLogger;
        return self::$baseLogger->withName($name);
    }

    private static function createFileLogger()
    {
        //self::debug('Creating file logger.');
        self::$baseLogger = new Logger('Common');
        //set up a buffered html and rotating file handler as our defaults for every case
        $logLev=self::getLogLevel();
        if(self::$htmlLogging)
        {
            $buff=new LoggingBufferHandler($logLev);
            $buff->setFormatter(new HtmlRowFormatter());
            self::$baseLogger->pushHandler($buff);
        }
        if(self::$consoleLogging)
        {
            $buff=new StdOutHandler($logLev);
            self::$baseLogger->pushHandler($buff);
        }
        $rfh=new RotatingFileHandler(realpath(dirname(__FILE__)).Config::get('LOG_FILE'),14,$logLev,true,0666);
        $rfh->setFormatter(new LineFormatter("[%datetime%][%extra.uid%][%extra.class%::%extra.function%(%extra.line%)] %channel%.%level_name%: %message%\n",null,false,true));
        self::$baseLogger->pushHandler($rfh);
        //support toggling off/on overall
        self::$baseLogger->pushHandler(new LoggingToggleHandler());
        //tag additional information onto the output
        self::$baseLogger->pushProcessor(new UidProcessor());
        self::$baseLogger->pushProcessor(new IntrospectionProcessor());
    }

    /**
     * Attach MySqlHandler using the independent logging database connection.
     *
     * @return void
     * @throws Exception When database, SSL, or handler setup fails; createLogger handles fallback.
     */
    private static function createDbLogger()
    {
        //self::debug('creating db logger');
        self::$baseLogger = new Logger('Common');
        //set up a buffered html and rotating file handler as our defaults for every case
        $logLev=self::getLogLevel();
        if(self::$htmlLogging)
        {
            //self::debug('creating html bugger logger');
            $buff=new LoggingBufferHandler($logLev);
            $buff->setFormatter(new HtmlRowFormatter());
            self::$baseLogger->pushHandler($buff);
        }
        if(self::$consoleLogging)
        {
            //self::debug('creating console logger');
            $buff=new StdOutHandler($logLev);
            self::$baseLogger->pushHandler($buff);
        }
        $pdo=self::getPdoConn();
        //self::debug('creating mysql handler');
        $msh=new MySQLHandler($pdo,Config::get('DB_LOG_TABLE'),array('uid','class','function','line'),$logLev);
        self::$baseLogger->pushHandler($msh);
        //support toggling off/on overall
        self::$baseLogger->pushHandler(new LoggingToggleHandler());
        //tag additional information onto the output
        self::$baseLogger->pushProcessor(new UidProcessor());
        self::$baseLogger->pushProcessor(new IntrospectionProcessor());
    }
    /**
     * Get the log output level we should run at
     * @return int 100 to 600.
     */
    private static function getLogLevel()
    {
        $logLevString=strtolower(Config::get('LOG_LEV'));
        if(strcmp($logLevString,'debug')===0)
            return Logger::DEBUG;
        if(strcmp($logLevString,'info')===0)
            return Logger::INFO;
        if(strcmp($logLevString,'notice')===0)
            return Logger::NOTICE;
        if(strcmp($logLevString,'warning')===0)
            return Logger::WARNING;
        if(strcmp($logLevString,'error')===0)
            return Logger::ERROR;
        if(strcmp($logLevString,'critical')===0)
            return Logger::CRITICAL;
        if(strcmp($logLevString,'alert')===0)
            return Logger::ALERT;
        if(strcmp($logLevString,'emergency')===0)
            return Logger::EMERGENCY;
        return Logger::NOTICE;
    }
    /**
     * Turn logging on (default is on)
     */
    public static function setLoggingOn()
    {
        self::$loggingOn=true;
    }
    /**
     * Turn logging off (default is on)
     */
    public static function setLoggingOff()
    {
        self::$loggingOn=false;
    }

    public static function isLoggingOn()
    {
        return self::$loggingOn;
    }

    public static function getHtmlLog()
    {
        return "<table>".LoggingBufferHandler::getBuffer()."</table>";
    }

    /**
     * Connect to the logging database with optional MySQL SSL constructor options.
     *
     * DB_LOG_* credentials never inherit application DB_* values. Certificate
     * settings name readable PEM files using absolute paths or paths relative
     * to the application root, independent of the working directory. Server certificate
     * verification defaults to true; only an explicit false setting disables it.
     * SSL options must be supplied before PDO opens the connection.
     *
     * @return PDO Independent logging connection using the utf8mb4 character set.
     * @throws InvalidArgumentException When an SSL file is unreadable or the verification setting is invalid.
     * @throws RuntimeException When the PDO MySQL driver lacks a requested SSL option.
     * @throws PDOException When connection or SSL negotiation fails.
     * @throws FileNotExistException When Commonpub configuration cannot be initialized.
     */
    private static function getPdoConn(): PDO
    {
        $options=[];
        // PHP 8.4 introduced driver classes; the PDO aliases are deprecated on 8.5+.
        $sslAttributePrefix=class_exists(\Pdo\Mysql::class) ? 'Pdo\\Mysql::ATTR_SSL_' : 'PDO::MYSQL_ATTR_SSL_';
        foreach(['CA', 'CERT', 'KEY'] as $suffix)
        {
            $setting='DB_LOG_SSL_'.$suffix;
            $path=Config::get($setting);
            if($path!==false && $path!=='')
            {
                // Resolve only supplied files. A missing file must fail before PDO connects.
                $path=Config::resolveApplicationPath($path);
                if(!is_file($path) || !is_readable($path))
                    throw new InvalidArgumentException($setting.' must refer to a readable PEM file.');
                if(!defined($sslAttributePrefix.$suffix))
                    throw new RuntimeException('The PDO MySQL driver does not support '.$setting.'.');
                $options[constant($sslAttributePrefix.$suffix)]=$path;
            }
        }
        $verification=Config::get('DB_LOG_SSL_VERIFY_SERVER_CERT');
        if($verification!==false && $verification!=='')
        {
            $verification=strtolower($verification);
            if($verification!=='true' && $verification!=='false')
                throw new InvalidArgumentException('DB_LOG_SSL_VERIFY_SERVER_CERT must be true or false.');
        }
        if($options!==[] || ($verification!==false && $verification!==''))
        {
            if(!defined($sslAttributePrefix.'VERIFY_SERVER_CERT'))
                throw new RuntimeException('The PDO MySQL driver does not support DB_LOG_SSL_VERIFY_SERVER_CERT.');
            $options[constant($sslAttributePrefix.'VERIFY_SERVER_CERT')]=$verification!=='false';
        }
        $pdo=new PDO(
            'mysql:host='.Config::get('DB_LOG_HOST').';port='.Config::get('DB_LOG_PORT').';dbname='.Config::get('DB_LOG_DATABASE').';charset=utf8mb4',
            Config::get('DB_LOG_LOGIN'),
            Config::get('DB_LOG_PASSWORD'),
            $options);
        return $pdo;
    }

    /**
     * Delete expired database log entries using the same optional SSL configuration.
     *
     * Keeps at least seven days of records. Connection and deletion failures are
     * passed to the caller; this maintenance operation does not create a logger.
     *
     * @param int $daysAgo number of days back to save logs
     * @return void
     * @throws InvalidArgumentException When logging SSL configuration is invalid.
     * @throws RuntimeException When the PDO MySQL driver lacks a requested SSL option.
     * @throws PDOException When the logging connection or deletion fails.
     * @throws FileNotExistException When Commonpub configuration cannot be initialized.
     */
    public static function truncateLog($daysAgo=30)
    {
        if(Config::get('DB_LOG_TABLE'))//nothing to truncate if it's not a db log
        {
            //failsafe at 7 days
            $daysAgo=max(7,$daysAgo);

            $pdo=self::getPdoConn();
            $pdo->exec(
                'delete from `'.Config::get('DB_LOG_TABLE').'` where `time`<\''.date('Y-m-d',strtotime("-$daysAgo days")).'\''
            );
        }
    }

    public static function debug($string)
    {
        //nothing
    }

}
