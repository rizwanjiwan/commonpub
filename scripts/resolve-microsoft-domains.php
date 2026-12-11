<?php

declare(strict_types=1);

/**
 * Print reviewable customer-domain mappings using public Microsoft metadata only.
 *
 * Arguments are documented by --help. JSON goes to stdout, diagnostics to stderr.
 * No application configuration, sessions, secrets, or authentication paths are loaded.
 */

use GuzzleHttp\Client;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use rizwanjiwan\common\classes\MicrosoftDomainLookupCommand;

// Keep PHP diagnostics on stderr too, so dependency notices cannot corrupt JSON stdout.
ini_set('display_errors', 'stderr');
require_once dirname(__DIR__).'/vendor/autoload.php';

$log = new Logger('MicrosoftDomainLookup', [new StreamHandler(STDERR, Level::Info)]);
$command = new MicrosoftDomainLookupCommand(new Client(), $log, STDOUT);
exit($command->run(array_slice($argv, 1)));
