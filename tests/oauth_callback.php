<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Provider\AbstractProvider;
use Monolog\Handler\NullHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use rizwanjiwan\common\classes\Config;
use rizwanjiwan\common\classes\LogManager;
use rizwanjiwan\common\classes\PendingOAuthLogin;
use rizwanjiwan\common\classes\exceptions\AuthorizationException;
use rizwanjiwan\common\classes\exceptions\RejectedAuthorizationCodeException;
use rizwanjiwan\common\classes\GoogleOpenIdProvider;
use rizwanjiwan\common\classes\MicrosoftOpenIdProvider;
use rizwanjiwan\common\classes\UserIdentity;
use rizwanjiwan\common\traits\AuthenticationTrait;
use rizwanjiwan\common\web\Request;

ob_start();
require_once dirname(__DIR__).'/vendor/autoload.php';

/** Exercise the actual shared callback with real providers and mocked token responses. */
final class CallbackFixture
{
    use AuthenticationTrait { processCallback as public; }
    private AbstractProvider $provider;

    /**
     * @param AbstractProvider $provider Real OAuth client backed by queued HTTP responses.
     * @param Logger $log Production-style callback logger.
     */
    public function __construct(AbstractProvider $provider, Logger $log)
    {
        $this->provider = $provider;
        $this->log = $log;
    }

    /**
     * Supply a credentials-free provider at the existing factory boundary.
     * @param int $method Registered application sign-in method.
     * @param string $callback Registered callback URI.
     * @return AbstractProvider Prepared actual Google or Microsoft client.
     */
    private function createProvider(int $method, string $callback): AbstractProvider
    {
        return $this->provider;
    }
}

/**
 * Verify structured token errors, their exception category, and credential-free diagnostics.
 * @param int $method Google or Microsoft UserIdentity method.
 * @param string $error Structured OAuth token error.
 * @return void
 * @throws RuntimeException When errors are misclassified, missing, or expose provider bodies.
 */
function checkCallbackFailure(int $method, string $error): void
{
    (new ReflectionProperty(Config::class, 'envVars'))->setValue(null, ['AUTH_SECRET' => 'fixture-secret', 'ENV' => 'prod']);
    (new ReflectionProperty(UserIdentity::class, 'singelton'))->setValue(null, null);
    (new ReflectionProperty(LogManager::class, 'baseLogger'))->setValue(null, new Logger('identity', [new NullHandler()]));
    $_SESSION = [];
    $handler = new TestHandler();
    $logger = new Logger('callback-test', [$handler]);
    $provider = $method === UserIdentity::METHOD_GOOGLE
        ? new GoogleOpenIdProvider([], ['log' => $logger]) : new MicrosoftOpenIdProvider([], ['log' => $logger]);
    $provider->setHttpClient(new Client(['handler' => new MockHandler([new Response(400, ['Content-Type' => 'application/json'],
        json_encode(['error' => $error, 'error_description' => 'private-description',
            'error_codes' => [54005, 'private-value'], 'trace_id' => '11111111-2222-3333-4444-555555555555',
            'correlation_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'], JSON_THROW_ON_ERROR))])]));
    $fixture = new CallbackFixture($provider, $logger);
    $request = new Request();
    $request->routeParams = ['method' => $method, 'callback' => 'https://example.test/callback'];
    $fixture->login($request);
    $_GET = ['code' => 'private-code', 'state' => $_SESSION[PendingOAuthLogin::SESSION_KEY]['state']];
    $rejected = false;
    try
    {
        $fixture->processCallback($request);
    }
    catch (AuthorizationException $e)
    {
        $rejected = true;
        if (($e instanceof RejectedAuthorizationCodeException) !== ($error === 'invalid_grant') || $e->getPrevious() !== null)
            throw new RuntimeException('Unexpected token error category.');
        if (str_contains($e->getMessage(), 'private-'))
            throw new RuntimeException('Callback exception exposed provider data.');
    }
    $events = [];
    foreach ($handler->getRecords() as $record)
    {
        if (str_starts_with($record->message, 'SSO observation: '))
            $events[] = json_decode(substr($record->message, strlen('SSO observation: ')), false, 512, JSON_THROW_ON_ERROR);
    }
    if (!$rejected || count($events) !== 1 || $events[0]->failure_stage !== 'authorization code exchange')
        throw new RuntimeException('Missing token failure audit.');
    if ($method === UserIdentity::METHOD_AZURE_AD && ($events[0]->provider_error_codes !== [54005]
        || $events[0]->provider_trace_id !== '11111111-2222-3333-4444-555555555555'
        || $events[0]->provider_correlation_id !== 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'))
        throw new RuntimeException('Microsoft structured diagnostics were lost.');
    if (str_contains(json_encode($handler->getRecords(), JSON_THROW_ON_ERROR), 'private-'))
        throw new RuntimeException('Callback logs exposed credentials or raw provider errors.');
}

session_start();
try
{
    foreach ([UserIdentity::METHOD_GOOGLE, UserIdentity::METHOD_AZURE_AD] as $method)
    {
        checkCallbackFailure($method, 'invalid_grant');
        checkCallbackFailure($method, 'invalid_client');
    }
    echo "OAuth callback checks passed.\n";
}
finally
{
    $_SESSION = [];
    session_destroy();
    ob_end_flush();
}
