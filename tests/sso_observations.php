<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Provider\AbstractProvider;
use Microsoft\Graph\GraphRequestAdapter;
use Microsoft\Graph\GraphServiceClient;
use Microsoft\Graph\Core\GraphClientFactory;
use Microsoft\Graph\Core\Middleware\GraphRetryHandler;
use Microsoft\Kiota\Abstractions\Authentication\AnonymousAuthenticationProvider;
use Monolog\Handler\AbstractHandler;
use Monolog\Handler\NullHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Http\Message\RequestInterface;
use rizwanjiwan\common\classes\Config;
use rizwanjiwan\common\classes\exceptions\AuthorizationException;
use rizwanjiwan\common\classes\GoogleOpenIdProvider;
use rizwanjiwan\common\classes\LogManager;
use rizwanjiwan\common\classes\MicrosoftOpenIdProvider;
use rizwanjiwan\common\classes\PendingOAuthLogin;
use rizwanjiwan\common\classes\SsoObservation;
use rizwanjiwan\common\classes\UserIdentity;
use rizwanjiwan\common\traits\AuthenticationTrait;
use rizwanjiwan\common\web\Request;

// Keep headers available for real PHP session renewal, including on PHP versions
// whose installed dependencies emit the pre-existing Guzzle deprecation.
ob_start();
set_error_handler('handleSsoTestError');
require_once dirname(__DIR__).'/vendor/autoload.php';

const SSO_TEST_CLIENT_ID = '00000000-0000-0000-0000-000000000001';
const SSO_TEST_TENANT_ID = '11111111-2222-3333-4444-555555555555';
const SSO_TEST_OBJECT_ID = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
const SSO_TEST_CALLBACK = 'https://example.test/callback';

/** Records real provider HTTP requests while returning queued responses without network access. */
final class SsoRecordingHandler
{
    private MockHandler $handler;
    /** @var RequestInterface[] Requests made by the actual League or Graph client. */
    public array $requests = [];
    /** @var array<array<string, mixed>> Transport options supplied at the HTTP boundary. */
    public array $requestOptions = [];

    /** @param array<Response|Throwable> $responses Responses consumed by the real SDK clients. */
    public function __construct(array $responses)
    {
        $this->handler = new MockHandler($responses);
    }

    /**
     * Queue responses once a real login has generated its nonce.
     * @param Response|Throwable ...$responses Additional mock endpoint results.
     * @return void
     */
    public function append(Response|Throwable ...$responses): void
    {
        $this->handler->append(...$responses);
    }

    /** @return void Clear queued responses before simulating a metadata endpoint failure. */
    public function reset(): void
    {
        $this->handler->reset();
    }

    /**
     * Capture the request before the normal mock handler consumes its response.
     * @param RequestInterface $request Actual SDK request.
     * @param array<string, mixed> $options Guzzle transport options.
     * @return PromiseInterface Mock response promise.
     * @throws OutOfBoundsException When a test unexpectedly makes an extra HTTP request.
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $this->requests[] = $request;
        $this->requestOptions[] = $options;
        return ($this->handler)($request, $options);
    }
}

/** Uses the real shared login/callback methods and real provider clients with mocked HTTP only. */
final class SsoCallbackFixture
{
    use AuthenticationTrait { processCallback as public; processLogout as public; }

    private AbstractProvider $provider;
    private GraphServiceClient $graph;

    /**
     * @param AbstractProvider $provider Actual Google or Microsoft provider.
     * @param Logger $log Callback logger capturing audit messages.
     * @param GraphServiceClient $graph Actual Graph SDK backed by mock HTTP.
     */
    public function __construct(AbstractProvider $provider, Logger $log, GraphServiceClient $graph)
    {
        $this->provider = $provider;
        $this->log = $log;
        $this->graph = $graph;
    }

    /**
     * Supply credentials-free clients while exercising all shared callback logic.
     * @param int $method Registered sign-in method.
     * @param string $callback Registered callback URI.
     * @return AbstractProvider Prepared real OAuth client.
     */
    private function createProvider(int $method, string $callback): AbstractProvider
    {
        return $this->provider;
    }

    /**
     * Supply the real Graph SDK with its HTTP transport mocked.
     * @param string $accessToken Opaque fixture token.
     * @param bool $diagnostic Whether this is the optional classification lookup.
     * @return GraphServiceClient Graph SDK, without replacing its profile parsing.
     */
    private function createGraphClient(string $accessToken, bool $diagnostic = false): GraphServiceClient
    {
        return $this->graph;
    }
}

/** Keeps the clients, transports, request, and audit sink for one callback together. */
final class SsoTestCase
{
    public readonly AbstractProvider $provider;
    public readonly SsoRecordingHandler $providerHttp;
    public readonly SsoRecordingHandler $graphHttp;
    public readonly TestHandler $logs;
    public readonly SsoCallbackFixture $fixture;
    public readonly Request $request;

    /**
     * @param int $method Sign-in method to exercise.
     * @param array<Response|Throwable> $providerResponses Token and metadata endpoint responses.
     * @param array<Response|Throwable> $graphResponses Required profile and optional classification responses.
     * @param bool $pkce Enable library PKCE in this test only; production providers omit it.
     */
    public function __construct(int $method, array $providerResponses = [], array $graphResponses = [], bool $pkce = false)
    {
        $options = ['clientId' => SSO_TEST_CLIENT_ID, 'clientSecret' => 'private-client-secret', 'redirectUri' => SSO_TEST_CALLBACK];
        if ($pkce)
            $options['pkceMethod'] = AbstractProvider::PKCE_METHOD_S256;
        if ($method === UserIdentity::METHOD_GOOGLE)
            $this->provider = new GoogleOpenIdProvider($options);
        else
            $this->provider = new MicrosoftOpenIdProvider($options + [
                'urlAuthorize' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
                'urlAccessToken' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
                'urlResourceOwnerDetails' => '', 'scopes' => 'openid profile offline_access User.Read',
            ]);
        $this->providerHttp = new SsoRecordingHandler($providerResponses);
        $this->provider->setHttpClient(new Client(['handler' => $this->providerHttp]));
        $this->graphHttp = new SsoRecordingHandler($graphResponses);
        $graph = ssoGraphClient($this->graphHttp);
        $this->logs = new TestHandler();
        $this->fixture = new SsoCallbackFixture($this->provider, new Logger('sso-test', [$this->logs]), $graph);
        $this->request = new Request();
        $this->request->routeParams = ['method' => $method, 'callback' => SSO_TEST_CALLBACK];
    }

    /**
     * Start the actual shared login to generate state and nonce in the real PHP session.
     * @return PendingOAuthLogin Typed pending request created by AuthenticationTrait::login().
     * @throws RuntimeException When login failed to store the generated state.
     */
    public function start(): PendingOAuthLogin
    {
        $this->fixture->login($this->request);
        $pending = PendingOAuthLogin::fromSession($_SESSION[PendingOAuthLogin::SESSION_KEY] ?? null);
        requireSsoCheck($pending !== null && $pending->state === $this->provider->getState()
            && $_SESSION['oauth2state'] === $pending->state, 'Login did not save the generated state.');
        $_GET['state'] = $pending->state;
        return $pending;
    }

    /**
     * Read the actual serialized audit event written by the callback.
     * @return stdClass Decoded log payload at the serialization boundary.
     * @throws RuntimeException When the callback did not produce exactly one audit event.
     */
    public function audit(): stdClass
    {
        $events = [];
        foreach ($this->logs->getRecords() as $record)
        {
            if (str_starts_with($record->message, 'SSO observation: '))
                $events[] = json_decode(substr($record->message, strlen('SSO observation: ')), false, 512, JSON_THROW_ON_ERROR);
        }
        requireSsoCheck(count($events) === 1, 'Expected one callback observation.');
        return $events[0];
    }
}

/** Fails only observation logging to verify that a new audit sink cannot gate legacy login. */
final class FailingSsoAuditHandler extends AbstractHandler
{
    /**
     * @param LogRecord $record Callback log record.
     * @return bool False for legacy records so other handlers can receive them.
     * @throws RuntimeException For the new audit event only.
     */
    public function handle(LogRecord $record): bool
    {
        if (str_starts_with($record->message, 'SSO observation: '))
            throw new RuntimeException('private-audit-sink-error');
        return false;
    }
}

/**
 * Assert a behavior at the shared authentication boundary.
 * @param bool $condition Expected behavior.
 * @param string $message Failure explanation without fixture credentials.
 * @return void
 * @throws RuntimeException When the behavior differs from the approved rollout.
 */
function requireSsoCheck(bool $condition, string $message): void
{
    if (!$condition)
        throw new RuntimeException($message);
}

/**
 * Fail on new PHP diagnostics while isolating two known installed-dependency deprecations.
 * @param int $severity PHP diagnostic severity.
 * @param string $message Diagnostic description.
 * @param string $file Owning source file.
 * @param int $line Source line producing the diagnostic.
 * @return bool True only for the two exact known PHP 8.6 dependency deprecations.
 * @throws ErrorException For all other diagnostics, including warnings from the new code.
 */
function handleSsoTestError(int $severity, string $message, string $file, int $line): bool
{
    if ($severity === E_DEPRECATED
        && (($message === 'Using "is" as a class name is deprecated since 8.6'
                && str_ends_with($file, '/vendor/guzzlehttp/promises/src/Is.php'))
            || ($message === 'Function is_double() is deprecated since 8.6, use is_float() instead'
                && str_ends_with($file, '/vendor/stduritemplate/stduritemplate/src/StdUriTemplate.php'))))
        return true;
    throw new ErrorException($message, 0, $severity, $file, $line);
}

/**
 * Keep Graph's actual URL-replacement middleware while supplying a recording mock transport.
 * @param SsoRecordingHandler $http Endpoint responses, with outgoing requests captured.
 * @return GraphServiceClient Real Graph SDK with retries disabled for deterministic failure tests.
 */
function ssoGraphClient(SsoRecordingHandler $http): GraphServiceClient
{
    $stack = GraphClientFactory::getDefaultHandlerStack($http);
    $stack->remove(GraphRetryHandler::HANDLER_NAME);
    return GraphServiceClient::createWithRequestAdapter(new GraphRequestAdapter(new AnonymousAuthenticationProvider(),
        GraphClientFactory::createWithConfig(['handler' => $stack, 'timeout' => 2, 'connect_timeout' => 1, 'allow_redirects' => false])));
}

/**
 * Reset application configuration, identity, and browser data between independent examples.
 * @param array<string, string> $configuration Existing configuration overrides, not new SSO policies.
 * @return void
 */
function resetSsoCase(array $configuration = []): void
{
    (new ReflectionProperty(Config::class, 'envVars'))->setValue(null,
        $configuration + ['AUTH_SECRET' => 'fixture-secret', 'ENV' => 'prod']);
    (new ReflectionProperty(LogManager::class, 'baseLogger'))->setValue(null, new Logger('identity-test', [new NullHandler()]));
    (new ReflectionProperty(UserIdentity::class, 'singelton'))->setValue(null, null);
    $_SESSION = [];
    $_GET = ['code' => 'private-code'];
}

/**
 * Encode a provider response through the real HTTP/JSON parsing boundary.
 * @param array<string, mixed> $payload Provider or Graph serialization payload.
 * @param int $status HTTP status for successful and failing enrichment cases.
 * @return Response Mock HTTP response.
 */
function ssoJsonResponse(array $payload, int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
}

/**
 * Construct the original Google profile with optional organization evidence supplied by each test.
 * @param array<string, mixed> $attributes Google UserInfo response additions or replacements.
 * @return SsoTestCase Real shared Google callback fixture.
 */
function googleSsoCase(array $attributes = []): SsoTestCase
{
    return new SsoTestCase(UserIdentity::METHOD_GOOGLE, [
        ssoJsonResponse(['access_token' => 'private-access-token', 'token_type' => 'Bearer']),
        ssoJsonResponse($attributes + ['sub' => 'stable-google-sub', 'name' => 'Test User', 'email' => 'u@example.test']),
    ]);
}

/**
 * Verify the production audit and optional session record contain no OAuth secrets.
 * @param SsoTestCase $case Completed callback fixture.
 * @param PendingOAuthLogin|null $pending Flow-binding secrets to ensure were not logged.
 * @return void
 * @throws RuntimeException When logs or retained metadata contain credentials or browser-binding secrets.
 */
function requireSsoSanitization(SsoTestCase $case, ?PendingOAuthLogin $pending = null): void
{
    $output = json_encode($case->logs->getRecords(), JSON_THROW_ON_ERROR)
        .json_encode($_SESSION[SsoObservation::SESSION_KEY] ?? null, JSON_THROW_ON_ERROR);
    foreach (['private-code', 'private-access-token', 'private-client-secret', 'private-provider-message'] as $secret)
        requireSsoCheck(!str_contains($output, $secret), 'A diagnostic exposed a credential.');
    if ($pending !== null)
    {
        requireSsoCheck(!str_contains($output, $pending->state), 'A diagnostic exposed OAuth state.');
        if ($pending->nonce !== null)
            requireSsoCheck(!str_contains($output, $pending->nonce), 'A diagnostic exposed an OIDC nonce.');
        if ($pending->pkceVerifier !== null)
            requireSsoCheck(!str_contains($output, $pending->pkceVerifier), 'A diagnostic exposed a PKCE verifier.');
    }
}

session_start();
try
{
    // An approved email suffix is still accepted for consumer, unverified, and
    // unrelated hosted-domain profiles. The evidence makes those cases visible.
    foreach ([null, false, true] as $verified)
    {
        foreach ([null, 'outside.test', 'example.test'] as $hostedDomain)
        {
            resetSsoCase(['AUTH_ALLOWED_DOMAINS' => 'example.test']);
            $attributes = [];
            if ($verified !== null)
                $attributes['email_verified'] = $verified;
            if ($hostedDomain !== null)
                $attributes['hd'] = $hostedDomain;
            $case = googleSsoCase($attributes);
            $pending = $case->start();
            $oldSessionId = session_id();
            $case->fixture->processCallback($case->request);
            $audit = $case->audit();
            $identity = UserIdentity::singleton();
            requireSsoCheck($identity->isAuthed() && $identity->getDomain() === 'example.test', 'Google evidence changed legacy authorization.');
            requireSsoCheck($audit->google_email_verified === $verified && $audit->google_hosted_domain === $hostedDomain
                && $audit->subject === 'stable-google-sub' && $audit->legacy_authorization === 'allowed', 'Google evidence was lost.');
            requireSsoCheck($oldSessionId !== session_id() && $audit->session_renewal === 'renewed', 'Successful login did not renew the session ID.');
            requireSsoCheck(abs($_SESSION['expiry'] - time() - 43200) <= 2, 'SSO observation changed the twelve-hour expiry.');
            requireSsoCheck($pending->pkceVerifier === null && $case->provider->getPkceCode() === null, 'Production Google PKCE was activated.');
            requireSsoSanitization($case, $pending);
        }
    }

    resetSsoCase();
    $case = googleSsoCase(['hd' => 'example.test', 'email_verified' => 'false']);
    $case->fixture->processCallback($case->request);
    requireSsoCheck(UserIdentity::singleton()->isAuthed() && $case->audit()->google_email_verified === null
        && $case->audit()->diagnostic_error === 'invalid_google_email_verification_type', 'Malformed Google metadata was coerced into verified evidence.');

    // Every newly detected state defect remains non-enforcing in this rollout.
    foreach (['missing', 'malformed', 'mismatch', 'expired', 'cross_provider', 'callback_mismatch', 'missing_pending', 'malformed_pending'] as $stateResult)
    {
        resetSsoCase(['AUTH_ALLOWED_DOMAINS' => 'example.test']);
        $case = googleSsoCase();
        $pending = $case->start();
        if ($stateResult === 'missing')
            unset($_GET['state']);
        elseif ($stateResult === 'malformed')
            $_GET['state'] = ['array-query-value'];
        elseif ($stateResult === 'mismatch')
            $_GET['state'] = 'wrong-state';
        elseif ($stateResult === 'expired')
            $_SESSION[PendingOAuthLogin::SESSION_KEY] = (new PendingOAuthLogin($pending->method, $pending->callback,
                $pending->state, time() - PendingOAuthLogin::MAX_AGE_SECONDS - 1, null))->toSession();
        elseif ($stateResult === 'cross_provider')
            $_SESSION[PendingOAuthLogin::SESSION_KEY] = (new PendingOAuthLogin(UserIdentity::METHOD_AZURE_AD, $pending->callback,
                $pending->state, time(), 'private-nonce'))->toSession();
        elseif ($stateResult === 'callback_mismatch')
            $case->request->routeParams['callback'] = 'https://example.test/other';
        elseif ($stateResult === 'missing_pending')
            unset($_SESSION[PendingOAuthLogin::SESSION_KEY]);
        elseif ($stateResult === 'malformed_pending')
            $_SESSION[PendingOAuthLogin::SESSION_KEY] = 'invalid-record';
        $case->fixture->processCallback($case->request);
        requireSsoCheck(UserIdentity::singleton()->isAuthed() && $case->audit()->state_validation === $stateResult,
            'State observation unexpectedly rejected login or misclassified '.$stateResult.'.');
        requireSsoCheck(!isset($_SESSION[PendingOAuthLogin::SESSION_KEY]), 'State was not consumed once.');
        requireSsoSanitization($case, $pending);
    }

    resetSsoCase();
    $case = googleSsoCase();
    $pending = $case->start();
    $case->fixture->processCallback($case->request);
    $case->providerHttp->append(ssoJsonResponse(['access_token' => 'private-access-token', 'token_type' => 'Bearer']),
        ssoJsonResponse(['sub' => 'stable-google-sub', 'name' => 'Test User', 'email' => 'u@example.test']));
    $case->logs->clear();
    $case->fixture->processCallback($case->request);
    requireSsoCheck(UserIdentity::singleton()->isAuthed() && $case->audit()->state_validation === 'replayed', 'Replayed state changed the legacy decision.');

    // Exercise the library's verifier restoration across separate login/callback provider instances.
    resetSsoCase();
    $case = new SsoTestCase(UserIdentity::METHOD_GOOGLE, [], [], true);
    $pending = $case->start();
    requireSsoCheck(is_string($pending->pkceVerifier) && strlen($pending->pkceVerifier) >= 43, 'League PKCE support did not generate a verifier.');
    $callbackProvider = new GoogleOpenIdProvider(['clientId' => SSO_TEST_CLIENT_ID, 'redirectUri' => SSO_TEST_CALLBACK]);
    $callbackProvider->setHttpClient(new Client(['handler' => $case->providerHttp]));
    $case->providerHttp->append(ssoJsonResponse(['access_token' => 'private-access-token', 'token_type' => 'Bearer']),
        ssoJsonResponse(['sub' => 'stable-google-sub', 'name' => 'Test User', 'email' => 'u@example.test']));
    $graph = ssoGraphClient($case->graphHttp);
    (new SsoCallbackFixture($callbackProvider, new Logger('pkce-test', [$case->logs]), $graph))->processCallback($case->request);
    parse_str((string)$case->providerHttp->requests[0]->getBody(), $tokenParameters);
    requireSsoCheck(($tokenParameters['code_verifier'] ?? null) === $pending->pkceVerifier, 'Callback lost the library PKCE verifier.');
    requireSsoCheck($case->audit()->pkce === 'prepared', 'PKCE-capable test flow was incorrectly reported as disabled.');
    requireSsoSanitization($case, $pending);

    // Use local RSA keys and signed JWTs with the actual Microsoft validator and Graph parser.
    $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    requireSsoCheck($privateKey !== false, 'Unable to create local signing fixture.');
    openssl_pkey_export($privateKey, $privatePem);
    $keyDetails = openssl_pkey_get_details($privateKey);
    $jwk = ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'fixture-key',
        'n' => JWT::urlsafeB64Encode($keyDetails['rsa']['n']), 'e' => JWT::urlsafeB64Encode($keyDetails['rsa']['e']),
        'issuer' => 'https://login.microsoftonline.com/{tenantid}/v2.0'];
    foreach (['valid', 'guest', 'personal', 'missing_token', 'bad_signature', 'unsupported_algorithm', 'malformed_token',
        'issuer_mismatch', 'audience_mismatch', 'expired', 'not_yet_valid', 'missing_expiry', 'invalid_tenant',
        'nonce_missing', 'nonce_mismatch', 'flow_unbound', 'key_issuer_mismatch', 'key_not_found', 'key_fetch_failed',
        'future_issued_at', 'untrusted_metadata', 'upn_fallback', 'legacy_denied',
        'graph_mismatch', 'classification_unavailable'] as $variant)
    {
        resetSsoCase(['AUTH_ALLOWED_DOMAINS' => $variant === 'legacy_denied' ? 'outside.test' : 'example.test']);
        $graphId = $variant === 'graph_mismatch' ? 'bbbbbbbb-cccc-dddd-eeee-ffffffffffff' : SSO_TEST_OBJECT_ID;
        $graphResponses = [ssoJsonResponse(['id' => $graphId, 'displayName' => 'Test User', 'mail' => 'u@example.test',
            'userPrincipalName' => $variant === 'upn_fallback' ? 'u@example.test' : 'upn@outside.test'])];
        if ($variant === 'upn_fallback')
            $graphResponses[0] = ssoJsonResponse(['id' => $graphId, 'displayName' => 'Test User', 'mail' => null,
                'userPrincipalName' => 'u@example.test']);
        if ($variant === 'classification_unavailable')
            $graphResponses[] = ssoJsonResponse(['error' => ['code' => 'Forbidden', 'message' => 'private-provider-message']], 403);
        else
            $graphResponses[] = ssoJsonResponse(['id' => $graphId, 'userType' => $variant === 'guest' ? 'Guest' : 'Member']);
        $case = new SsoTestCase(UserIdentity::METHOD_AZURE_AD, [], $graphResponses);
        $pending = $case->start();
        requireSsoCheck($pending->nonce !== null && $pending->pkceVerifier === null, 'Microsoft login did not prepare an observation-only nonce.');
        $tenant = $variant === 'personal' ? MicrosoftOpenIdProvider::PERSONAL_TENANT_ID : SSO_TEST_TENANT_ID;
        $claims = ['aud' => SSO_TEST_CLIENT_ID, 'iss' => 'https://login.microsoftonline.com/'.$tenant.'/v2.0',
            'tid' => $tenant, 'oid' => SSO_TEST_OBJECT_ID, 'sub' => 'stable-ms-sub', 'ver' => '2.0',
            'iat' => time() - 10, 'nbf' => time() - 10, 'exp' => time() + 3600, 'nonce' => $pending->nonce];
        if ($variant === 'issuer_mismatch')
            $claims['iss'] = 'https://attacker.invalid/issuer';
        elseif ($variant === 'audience_mismatch')
            $claims['aud'] = 'different-client';
        elseif ($variant === 'expired')
        {
            $claims['iat'] = time() - 120;
            $claims['exp'] = time() - 60;
        }
        elseif ($variant === 'not_yet_valid')
            $claims['nbf'] = time() + 1800;
        elseif ($variant === 'missing_expiry')
            unset($claims['exp']);
        elseif ($variant === 'invalid_tenant')
            $claims['tid'] = 'not-a-tenant-guid';
        elseif ($variant === 'nonce_missing')
            unset($claims['nonce']);
        elseif ($variant === 'nonce_mismatch')
            $claims['nonce'] = 'private-wrong-nonce';
        elseif ($variant === 'flow_unbound')
            unset($_GET['state']);
        elseif ($variant === 'future_issued_at')
            $claims['iat'] = time() + 60;
        $idToken = JWT::encode($claims, $privatePem, 'RS256', 'fixture-key');
        if ($variant === 'bad_signature')
        {
            $segments = explode('.', $idToken);
            $idToken = $segments[0].'.'.$segments[1].'.'.JWT::urlsafeB64Encode(str_repeat('a', 256));
        }
        elseif ($variant === 'unsupported_algorithm')
            $idToken = JWT::encode($claims, str_repeat('a', 64), 'HS256', 'fixture-key');
        elseif ($variant === 'malformed_token')
            $idToken = 'not-a-jwt';
        $tokenResponse = ['access_token' => 'private-access-token', 'token_type' => 'Bearer'];
        if ($variant !== 'missing_token')
            $tokenResponse['id_token'] = $idToken;
        $case->providerHttp->append(ssoJsonResponse($tokenResponse));
        $case->providerHttp->append(ssoJsonResponse(['issuer' => 'https://login.microsoftonline.com/{tenantid}/v2.0',
            'jwks_uri' => $variant === 'untrusted_metadata' ? 'https://attacker.invalid/keys' : 'https://login.microsoftonline.com/common/discovery/v2.0/keys']));
        $responseKey = $jwk;
        if ($variant === 'key_issuer_mismatch')
            $responseKey['issuer'] = 'https://login.microsoftonline.com/22222222-2222-2222-2222-222222222222/v2.0';
        elseif ($variant === 'key_not_found')
            $responseKey['kid'] = 'other-key';
        if ($variant === 'key_fetch_failed')
        {
            $case->providerHttp->reset();
            $case->providerHttp->append(ssoJsonResponse($tokenResponse), ssoJsonResponse(['error' => 'private-provider-message'], 503));
        }
        else
            $case->providerHttp->append(ssoJsonResponse(['keys' => [$responseKey]]));
        try
        {
            $case->fixture->processCallback($case->request);
            requireSsoCheck($variant !== 'legacy_denied', 'Verified Microsoft identity bypassed the existing domain denial.');
        }
        catch (AuthorizationException $e)
        {
            requireSsoCheck($variant === 'legacy_denied' && !UserIdentity::singleton()->isAuthed()
                && !isset($_SESSION[SsoObservation::SESSION_KEY]), 'Microsoft diagnostics changed the legacy authorization result.');
        }
        $audit = $case->audit();
        requireSsoCheck(UserIdentity::singleton()->isAuthed() === ($variant !== 'legacy_denied')
            && $audit->legacy_authorization === ($variant === 'legacy_denied' ? 'denied' : 'allowed'), 'New Microsoft evidence changed '.$variant.'.');
        $expected = match ($variant) {
            'valid', 'guest', 'personal', 'graph_mismatch', 'classification_unavailable', 'upn_fallback', 'legacy_denied' => 'valid',
            'missing_token' => 'missing', 'bad_signature' => 'invalid_signature', 'malformed_token' => 'malformed',
            'missing_expiry', 'invalid_tenant' => 'invalid_claims', 'future_issued_at' => 'not_yet_valid',
            'untrusted_metadata' => 'key_fetch_failed', default => $variant,
        };
        requireSsoCheck($audit->id_token_validation === $expected, 'Incorrect Microsoft token observation for '.$variant.': '.$audit->id_token_validation.'.');
        if ($expected === 'valid')
            requireSsoCheck($audit->tenant_id === $tenant && $audit->object_id === SSO_TEST_OBJECT_ID && $audit->subject === 'stable-ms-sub'
                && $audit->unverified_tenant_id === null, 'Verified Microsoft identity was not preserved.');
        else
            requireSsoCheck($audit->tenant_id === null && $audit->object_id === null && $audit->subject === null,
                'Unverified Microsoft token identifiers were presented as verified.');
        if ($variant === 'guest')
            requireSsoCheck($audit->account_type === 'Guest', 'Guest classification was lost.');
        if ($variant === 'personal')
            requireSsoCheck($audit->personal_account === true, 'Personal-account classification was lost.');
        if ($variant === 'graph_mismatch')
            requireSsoCheck($audit->graph_identity_validation === 'mismatch', 'Graph/token mismatch was not detected.');
        if ($variant === 'classification_unavailable')
            requireSsoCheck($audit->graph_identity_validation === 'classification_unavailable', 'Graph enrichment failure was not observed.');
        requireSsoCheck(str_contains((string)$case->graphHttp->requests[1]->getUri(), 'userType'), 'Graph classification did not explicitly request userType.');
        requireSsoCheck($case->graphHttp->requests[1]->getUri()->getPath() === '/v1.0/me', 'Graph SDK /me URL replacement was lost.');
        foreach ($case->providerHttp->requests as $httpRequest)
            requireSsoCheck($httpRequest->getUri()->getHost() === 'login.microsoftonline.com', 'Token metadata followed an untrusted URL.');
        foreach ($case->providerHttp->requestOptions as $index => $transportOptions)
        {
            if ($index > 0)
                requireSsoCheck($transportOptions['timeout'] === 2 && $transportOptions['connect_timeout'] === 1
                    && $transportOptions['allow_redirects'] === false && $transportOptions['verify'] === true,
                    'Optional token metadata requests lost their timeout or TLS restrictions.');
        }
        requireSsoSanitization($case, $pending);
        requireSsoCheck(!str_contains(json_encode($case->logs->getRecords(), JSON_THROW_ON_ERROR), $idToken), 'An ID token was logged.');
    }

    resetSsoCase();
    $case = new SsoTestCase(UserIdentity::METHOD_AZURE_AD,
        [ssoJsonResponse(['access_token' => 'private-access-token', 'token_type' => 'Bearer'])],
        [ssoJsonResponse(['error' => ['code' => 'Forbidden', 'message' => 'private-provider-message']], 403)]);
    try
    {
        $case->fixture->processCallback($case->request);
        throw new RuntimeException('A failed required Graph lookup was accepted.');
    }
    catch (AuthorizationException $e)
    {
        requireSsoCheck(!UserIdentity::singleton()->isAuthed() && $case->audit()->legacy_authorization === 'not_reached'
            && $case->audit()->id_token_validation === 'not_observed',
            'Optional observation rescued a failed required provider lookup.');
        requireSsoSanitization($case);
    }

    resetSsoCase();
    $case = googleSsoCase();
    unset($_GET['code']);
    try
    {
        $case->fixture->processCallback($case->request);
        throw new RuntimeException('Missing authorization code was accepted.');
    }
    catch (AuthorizationException $e)
    {
        requireSsoCheck($e->getMessage() === 'Bad callback. Are you sure you clicked the login button?'
            && count($case->providerHttp->requests) === 0 && $case->audit()->failure_stage === 'callback',
            'Observation changed the original missing-code failure.');
    }

    // Preserve users-first/domain-second matching, including mixed-case legacy list behavior.
    foreach ([[], ['AUTH_ALLOWED_DOMAINS' => 'example.test'],
        ['AUTH_ALLOWED_USERS' => 'u@example.test', 'AUTH_ALLOWED_DOMAINS' => 'outside.test']] as $configuration)
    {
        resetSsoCase($configuration);
        $case = googleSsoCase();
        $case->fixture->processCallback($case->request);
        requireSsoCheck(UserIdentity::singleton()->isAuthed(), 'Existing allowlist success changed.');
    }
    foreach ([['AUTH_ALLOWED_DOMAINS' => 'outside.test'],
        ['AUTH_ALLOWED_USERS' => 'other@example.test', 'AUTH_ALLOWED_DOMAINS' => 'example.test'],
        ['AUTH_ALLOWED_USERS' => 'U@EXAMPLE.TEST'], ['AUTH_ALLOWED_USERS' => '']] as $configuration)
    {
        resetSsoCase($configuration);
        $case = googleSsoCase(['hd' => 'example.test', 'email_verified' => true]);
        try
        {
            $case->fixture->processCallback($case->request);
            throw new RuntimeException('Existing allowlist denial was bypassed.');
        }
        catch (AuthorizationException $e)
        {
            requireSsoCheck(!UserIdentity::singleton()->isAuthed() && $case->audit()->legacy_authorization === 'denied'
                && !isset($_SESSION[SsoObservation::SESSION_KEY]), 'Denied login retained a new authenticated identity or metadata.');
            requireSsoSanitization($case);
        }
    }

    // Optional metadata survives restoration, while absent or malformed metadata cannot reject sessions.
    resetSsoCase();
    $case = googleSsoCase(['hd' => 'example.test', 'email_verified' => true]);
    $case->fixture->processCallback($case->request);
    $expiry = $_SESSION['expiry'];
    $legacyToken = $_SESSION['token'];
    (new ReflectionProperty(UserIdentity::class, 'singelton'))->setValue(null, null);
    requireSsoCheck(UserIdentity::singleton()->getSsoObservation()?->subject === 'stable-google-sub'
        && $_SESSION['expiry'] === $expiry && $_SESSION['token'] === $legacyToken, 'Session metadata altered restoration or lifetime.');
    foreach ([null, ['version' => 999], 'malformed'] as $metadata)
    {
        $_SESSION[SsoObservation::SESSION_KEY] = $metadata;
        (new ReflectionProperty(UserIdentity::class, 'singelton'))->setValue(null, null);
        requireSsoCheck(UserIdentity::singleton()->isAuthed() && UserIdentity::singleton()->getSsoObservation() === null,
            'Optional metadata rejected an existing session.');
    }
    Config::set('AUTH_ALLOWED_USERS', 'other@example.test');
    (new ReflectionProperty(UserIdentity::class, 'singelton'))->setValue(null, null);
    requireSsoCheck(UserIdentity::singleton()->isAuthed(), 'Observation rollout introduced session allowlist revalidation.');
    $case->fixture->processLogout($case->request);
    requireSsoCheck(!UserIdentity::singleton()->isAuthed() && !isset($_SESSION[SsoObservation::SESSION_KEY]), 'Logout retained optional evidence.');

    resetSsoCase();
    $identity = UserIdentity::singleton();
    $identity->setIdentity('Test User', 'jiwan.ca', 'u@jiwan.ca', null, UserIdentity::METHOD_GOOGLE);
    requireSsoCheck($identity->isDeveloper() && $identity->getDomain() === 'jiwan.ca', 'Legacy developer/domain helpers changed.');
    $identity->setIdentity('Test User', 'example.test', 'u@example.test', null, UserIdentity::METHOD_DB, '42');
    requireSsoCheck($identity->isAuthed() && $identity->getDbId() === 42 && $identity->getSsoObservation() === null, 'Database login behavior changed.');
    resetSsoCase(['ENV' => 'dev', 'LOGIN_BYPASS' => 'true']);
    requireSsoCheck(UserIdentity::singleton()->isAuthed() && UserIdentity::singleton()->getMethod() === UserIdentity::METHOD_DEV_MODE,
        'Development bypass acquired an SSO restriction.');

    resetSsoCase();
    $case = googleSsoCase();
    $logger = new Logger('failing-audit-test', [new FailingSsoAuditHandler()]);
    (new SsoCallbackFixture($case->provider, $logger, $graph))->processCallback($case->request);
    requireSsoCheck(UserIdentity::singleton()->isAuthed(), 'New audit logging failure denied login.');

    echo "SSO observation checks passed.\n";
}
finally
{
    $_SESSION = [];
    session_destroy();
    restore_error_handler();
    ob_end_flush();
}
