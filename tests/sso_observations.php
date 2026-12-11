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


/** Microsoft provider with the actual Graph SDK and a fixture-owned HTTP transport. */
final class SsoMicrosoftProvider extends MicrosoftOpenIdProvider
{
    public GraphServiceClient $graph;

    /**
     * Keep profile parsing and query generation inside the real SDK.
     * @param string $accessToken Opaque fixture credential.
     * @return GraphServiceClient Real SDK with only HTTP responses mocked.
     */
    protected function createGraphClient(string $accessToken): GraphServiceClient
    {
        return $this->graph;
    }
}

/** Exercise the real shared login/callback without application credentials. */
final class SsoCallbackFixture
{
    use AuthenticationTrait { processCallback as public; processLogout as public; }
    private AbstractProvider $provider;

    /**
     * @param AbstractProvider $provider Actual Google or Microsoft provider under test.
     * @param Logger $log Callback logger receiving production-format events.
     */
    public function __construct(AbstractProvider $provider, Logger $log)
    {
        $this->provider = $provider;
        $this->log = $log;
    }

    /**
     * Supply the fixture provider while preserving shared callback behavior.
     * @param int $method Registered sign-in method.
     * @param string $callback Registered redirect URI.
     * @return AbstractProvider Prepared provider backed by mocked HTTP.
     */
    private function createProvider(int $method, string $callback): AbstractProvider
    {
        return $this->provider;
    }
}

/** Typed fixture containing real provider clients, transports and production audit events. */
final class SsoTestCase
{
    public readonly AbstractProvider $provider;
    public readonly SsoRecordingHandler $providerHttp;
    public readonly SsoRecordingHandler $graphHttp;
    public readonly TestHandler $logs;
    public readonly SsoCallbackFixture $fixture;
    public readonly Request $request;

    /** @param int $method Google or Microsoft UserIdentity method. */
    public function __construct(int $method)
    {
        $this->logs = new TestHandler();
        $logger = new Logger('sso-test', [$this->logs]);
        $options = ['clientId' => SSO_TEST_CLIENT_ID, 'clientSecret' => 'private-client-secret', 'redirectUri' => SSO_TEST_CALLBACK];
        $this->provider = $method === UserIdentity::METHOD_GOOGLE
            ? new GoogleOpenIdProvider($options, ['log' => $logger])
            : new SsoMicrosoftProvider($options, ['log' => $logger]);
        $this->providerHttp = new SsoRecordingHandler([]);
        $this->provider->setHttpClient(new Client(['handler' => $this->providerHttp]));
        $this->graphHttp = new SsoRecordingHandler([]);
        if ($this->provider instanceof SsoMicrosoftProvider)
            $this->provider->graph = ssoGraphClient($this->graphHttp);
        $this->fixture = new SsoCallbackFixture($this->provider, $logger);
        $this->request = new Request();
        $this->request->routeParams = ['method' => $method, 'callback' => SSO_TEST_CALLBACK];
    }

    /**
     * Start real authorization and restore its state into the simulated callback.
     * @return PendingOAuthLogin Actual nonce, state and S256 verifier saved in the PHP session.
     * @throws RuntimeException When authorization did not prepare a secure pending attempt.
     */
    public function start(): PendingOAuthLogin
    {
        $this->fixture->login($this->request);
        $pending = PendingOAuthLogin::fromSession($_SESSION[PendingOAuthLogin::SESSION_KEY] ?? null);
        requireSsoCheck($pending !== null && $pending->state === $this->provider->getState()
            && $pending->nonce !== null && $pending->pkceVerifier !== null, 'Login did not prepare state, nonce and PKCE.');
        $_GET['state'] = $pending->state;
        return $pending;
    }

    /**
     * Read the callback's actual serialized production event.
     * @return stdClass Safe JSON audit payload.
     * @throws RuntimeException When the callback did not produce exactly one event.
     */
    public function audit(): stdClass
    {
        $events = [];
        foreach ($this->logs->getRecords() as $record)
        {
            if (str_starts_with($record->message, 'SSO observation: '))
                $events[] = json_decode(substr($record->message, strlen('SSO observation: ')), false, 512, JSON_THROW_ON_ERROR);
        }
        requireSsoCheck(count($events) === 1, 'Expected one callback audit event.');
        return $events[0];
    }
}

/** Local RSA material signs genuine JWTs for both acceptance and rejection tests. */
final class SsoSigningFixture
{
    public readonly string $pem;
    /** @var array<string, string> JWKS serialization payload for the actual Firebase decoder. */
    public readonly array $jwk;

    /** @throws RuntimeException When OpenSSL cannot create the signing fixture. */
    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        requireSsoCheck($key !== false && openssl_pkey_export($key, $pem), 'Cannot create local RSA fixture.');
        $details = openssl_pkey_get_details($key);
        $this->pem = $pem;
        $this->jwk = ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'fixture-key',
            'n' => JWT::urlsafeB64Encode($details['rsa']['n']), 'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
            'issuer' => 'https://login.microsoftonline.com/{tenantid}/v2.0'];
    }
}

/**
 * Queue Google's real token, JWKS and profile responses.
 * @param SsoTestCase $case Google callback fixture.
 * @param PendingOAuthLogin $pending Actual browser-bound nonce.
 * @param SsoSigningFixture $keys RSA signing fixture.
 * @param array<string, mixed> $changes ID-token serialization overrides, including malformed claims.
 * @param array<string, mixed> $profileChanges UserInfo serialization overrides.
 * @param string|null $tokenOverride Explicit malformed/incorrectly signed token.
 * @return void
 */
function queueGoogle(SsoTestCase $case, PendingOAuthLogin $pending, SsoSigningFixture $keys, array $changes = [],
    array $profileChanges = [], ?string $tokenOverride = null): void
{
    $claims = $changes + ['iss' => 'https://accounts.google.com', 'aud' => SSO_TEST_CLIENT_ID,
        'sub' => 'stable-google-sub', 'iat' => time() - 10, 'exp' => time() + 3600, 'nonce' => $pending->nonce,
        'email' => 'u@example.test', 'email_verified' => true, 'hd' => 'example.test'];
    $signed = JWT::encode($claims, $keys->pem, 'RS256', 'fixture-key');
    if ($tokenOverride === 'bad_signature')
    {
        $parts = explode('.', $signed);
        $parts[2][0] = $parts[2][0] === 'A' ? 'B' : 'A';
        $tokenOverride = implode('.', $parts);
    }
    elseif ($tokenOverride === 'unsupported_algorithm')
        $tokenOverride = JWT::encode($claims, str_repeat('private-hmac-secret', 4), 'HS256', 'fixture-key');
    $case->providerHttp->append(ssoJsonResponse(['access_token' => 'private-access-token', 'token_type' => 'Bearer',
        'id_token' => $tokenOverride ?? $signed]),
        ssoJsonResponse(['keys' => [$keys->jwk]]),
        ssoJsonResponse($profileChanges + ['sub' => 'stable-google-sub', 'email' => $claims['email'], 'name' => 'Test User']));
}

/**
 * Queue Microsoft's real token/discovery/JWKS and Graph SDK responses.
 * @param SsoTestCase $case Microsoft callback fixture.
 * @param PendingOAuthLogin $pending Actual browser-bound nonce.
 * @param SsoSigningFixture $keys RSA signing fixture.
 * @param array<string, mixed> $changes ID-token serialization overrides.
 * @param array<string, mixed> $profileChanges Graph response overrides.
 * @param string|null $tokenOverride Explicit malformed/incorrectly signed token.
 * @param array<string, mixed> $keyChanges JWKS key serialization overrides.
 * @return void
 */
function queueMicrosoft(SsoTestCase $case, PendingOAuthLogin $pending, SsoSigningFixture $keys, array $changes = [],
    array $profileChanges = [], ?string $tokenOverride = null, array $keyChanges = []): void
{
    $claims = $changes + ['ver' => '2.0', 'tid' => SSO_TEST_TENANT_ID, 'oid' => SSO_TEST_OBJECT_ID,
        'iss' => 'https://login.microsoftonline.com/'.SSO_TEST_TENANT_ID.'/v2.0', 'aud' => SSO_TEST_CLIENT_ID,
        'sub' => 'stable-ms-sub', 'iat' => time() - 10, 'nbf' => time() - 10, 'exp' => time() + 3600,
        'nonce' => $pending->nonce, 'email' => 'u@example.test'];
    $signed = JWT::encode($claims, $keys->pem, 'RS256', 'fixture-key');
    if ($tokenOverride === 'bad_signature')
    {
        $parts = explode('.', $signed);
        $parts[2][0] = $parts[2][0] === 'A' ? 'B' : 'A';
        $tokenOverride = implode('.', $parts);
    }
    elseif ($tokenOverride === 'unsupported_algorithm')
        $tokenOverride = JWT::encode($claims, str_repeat('private-hmac-secret', 4), 'HS256', 'fixture-key');
    $case->providerHttp->append(ssoJsonResponse(['access_token' => 'private-access-token', 'token_type' => 'Bearer',
        'id_token' => $tokenOverride ?? $signed]),
        ssoJsonResponse(['issuer' => 'https://login.microsoftonline.com/{tenantid}/v2.0',
            'jwks_uri' => 'https://login.microsoftonline.com/common/discovery/v2.0/keys']),
        ssoJsonResponse(['keys' => [$keyChanges + $keys->jwk]]));
    $case->graphHttp->append(ssoJsonResponse($profileChanges + ['id' => SSO_TEST_OBJECT_ID, 'displayName' => 'Test User',
        'mail' => 'u@example.test', 'userPrincipalName' => 'u@example.test', 'userType' => 'Member']));
}

/**
 * Run a callback and prove rejection happened before an identity was created.
 * @param SsoTestCase $case Prepared callback with malicious or incomplete evidence.
 * @param bool $existingIdentity Whether a previously accepted session must survive the rejected request.
 * @return stdClass Actual failure audit.
 * @throws RuntimeException When a rejected request grants access or leaks credentials.
 */
function rejectSsoCase(SsoTestCase $case, bool $existingIdentity = false): stdClass
{
    $rejected = false;
    try
    {
        $case->fixture->processCallback($case->request);
    }
    catch (AuthorizationException $e)
    {
        $rejected = true;
        requireSsoCheck($e->getPrevious() === null && !str_contains($e->getMessage(), 'private-'), 'Exception leaked provider data.');
    }
    requireSsoCheck($rejected && UserIdentity::singleton()->isAuthed() === $existingIdentity,
        'Invalid authentication was accepted or changed an existing identity.');
    requireSsoSanitization($case);
    return $case->audit();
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
    $keys = new SsoSigningFixture();
    // Legitimate Workspace and Gmail controls use real signatures, PKCE and profile parsing.
    foreach (['workspace', 'gmail', 'email_allowlist', 'issuer_without_scheme', 'gmail_domain'] as $variant)
    {
        $configuration = $variant === 'email_allowlist'
            ? ['AUTH_ALLOWED_USERS' => 'u@example.test', 'AUTH_ALLOWED_DOMAINS' => 'outside.test'] : [];
        if ($variant === 'gmail_domain')
            $configuration = ['AUTH_ALLOWED_DOMAINS' => 'gmail.com'];
        resetSsoCase($configuration);
        $case = new SsoTestCase(UserIdentity::METHOD_GOOGLE);
        $pending = $case->start();
        $changes = in_array($variant, ['gmail', 'gmail_domain'], true) ? ['email' => 'person@gmail.com', 'hd' => null] : [];
        if ($variant === 'issuer_without_scheme')
            $changes['iss'] = 'accounts.google.com';
        queueGoogle($case, $pending, $keys, $changes);
        $oldSession = session_id();
        $case->fixture->processCallback($case->request);
        $audit = $case->audit();
        requireSsoCheck(UserIdentity::singleton()->isAuthed() && $audit->id_token_validation === 'valid'
            && $audit->enforcement === 'enforced' && $audit->legacy_authorization === 'allowed', 'Valid Google sign-in failed.');
        requireSsoCheck($oldSession !== session_id() && $audit->session_renewal === 'renewed'
            && abs($_SESSION['expiry'] - time() - 43200) <= 2, 'Session renewal/lifetime changed.');
        parse_str((string)$case->providerHttp->requests[0]->getBody(), $parameters);
        requireSsoCheck($parameters['code_verifier'] === $pending->pkceVerifier, 'Google lost the PKCE verifier.');
        requireSsoCheck($audit->email_assurance === (in_array($variant, ['gmail', 'gmail_domain'], true) ? 'google_gmail' : 'google_workspace'),
            'Google email assurance was misclassified.');
        requireSsoSanitization($case, $pending);
        if ($variant === 'workspace')
        {
            // Reuse the provider after cache expiry and prove a fresh key request succeeds.
            (new ReflectionProperty(GoogleOpenIdProvider::class, 'signingKeysFetchedAt'))->setValue($case->provider, 0);
            $case->logs->clear();
            $pending = $case->start();
            queueGoogle($case, $pending, $keys);
            $case->fixture->processCallback($case->request);
            requireSsoCheck(count($case->providerHttp->requests) === 6 && UserIdentity::singleton()->isAuthed(),
                'Google retained signing keys beyond their cache lifetime.');
        }
    }

    foreach (['unverified', 'wrong_verification_type', 'external_email', 'unrelated_hd', 'wrong_email_domain',
        'wrong_user', 'profile_subject', 'audience', 'presenter', 'issuer', 'expired', 'future', 'missing_expiry',
        'nonce', 'missing_nonce', 'bad_signature', 'malformed_token', 'unsupported_algorithm', 'email_list'] as $variant)
    {
        $configuration = match ($variant) {
            'unrelated_hd', 'wrong_email_domain' => ['AUTH_ALLOWED_DOMAINS' => 'example.test'],
            'wrong_user' => ['AUTH_ALLOWED_USERS' => 'someone@example.test'],
            default => [],
        };
        resetSsoCase($configuration);
        $case = new SsoTestCase(UserIdentity::METHOD_GOOGLE);
        $pending = $case->start();
        $changes = match ($variant) {
            'unverified' => ['email_verified' => false],
            'wrong_verification_type' => ['email_verified' => 'true'],
            'external_email' => ['email' => 'person@hotmail.com', 'hd' => null],
            'unrelated_hd' => ['hd' => 'outside.test'],
            'wrong_email_domain' => ['email' => 'person@outside.test'],
            'audience' => ['aud' => 'another-client'],
            'presenter' => ['azp' => 'another-client'],
            'issuer' => ['iss' => 'https://attacker.invalid'],
            'expired' => ['iat' => time() - 100, 'exp' => time() - 10],
            'future' => ['iat' => time() + 100],
            'missing_expiry' => ['exp' => null],
            'nonce' => ['nonce' => 'private-wrong-nonce'],
            'missing_nonce' => ['nonce' => null],
            'email_list' => ['email' => 'u@example.test,admin@example.test'],
            default => [],
        };
        queueGoogle($case, $pending, $keys, $changes,
            $variant === 'profile_subject' ? ['sub' => 'someone-else'] : [],
            $variant === 'malformed_token' ? 'private-malformed-token' : (in_array($variant, ['bad_signature', 'unsupported_algorithm'], true) ? $variant : null));
        rejectSsoCase($case);
        requireSsoSanitization($case, $pending);
    }

    // Browser-binding errors must stop before any token exchange for either provider.
    foreach ([UserIdentity::METHOD_GOOGLE, UserIdentity::METHOD_AZURE_AD] as $method)
    {
        foreach (['missing', 'malformed', 'mismatch', 'expired', 'future', 'cross_provider', 'callback_mismatch',
            'missing_pending', 'malformed_pending', 'missing_pkce', 'missing_nonce', 'missing_code', 'array_code'] as $variant)
        {
            resetSsoCase();
            $case = new SsoTestCase($method);
            $pending = $case->start();
            if ($variant === 'missing')
                unset($_GET['state']);
            elseif ($variant === 'malformed')
                $_GET['state'] = ['array-query-value'];
            elseif ($variant === 'mismatch')
                $_GET['state'] = 'wrong-state';
            elseif ($variant === 'expired')
                $_SESSION[PendingOAuthLogin::SESSION_KEY]['createdAt'] = time() - PendingOAuthLogin::MAX_AGE_SECONDS - 1;
            elseif ($variant === 'future')
                $_SESSION[PendingOAuthLogin::SESSION_KEY]['createdAt'] = time() + 100;
            elseif ($variant === 'cross_provider')
                $_SESSION[PendingOAuthLogin::SESSION_KEY]['method'] = $method === UserIdentity::METHOD_GOOGLE ? 2 : 1;
            elseif ($variant === 'callback_mismatch')
                $case->request->routeParams['callback'] = 'https://example.test/other';
            elseif ($variant === 'missing_pending')
                unset($_SESSION[PendingOAuthLogin::SESSION_KEY]);
            elseif ($variant === 'malformed_pending')
                $_SESSION[PendingOAuthLogin::SESSION_KEY] = 'bad-record';
            elseif ($variant === 'missing_pkce')
                $_SESSION[PendingOAuthLogin::SESSION_KEY]['pkceVerifier'] = null;
            elseif ($variant === 'missing_nonce')
                $_SESSION[PendingOAuthLogin::SESSION_KEY]['nonce'] = null;
            elseif ($variant === 'missing_code')
                unset($_GET['code']);
            elseif ($variant === 'array_code')
                $_GET['code'] = ['invalid-array'];
            rejectSsoCase($case);
            requireSsoCheck(count($case->providerHttp->requests) === 0 && count($case->graphHttp->requests) === 0,
                'Invalid browser binding reached a provider endpoint: '.$variant);
            requireSsoSanitization($case, $pending);
        }
    }

    foreach (['domain', 'email', 'upn_fallback', 'unrestricted', 'two_customer_map'] as $variant)
    {
        $configuration = ['AUTH_ALLOWED_DOMAINS' => 'example.test',
            'AUTH_MS_DOMAIN_TENANTS' => json_encode(['example.test' => SSO_TEST_TENANT_ID], JSON_THROW_ON_ERROR)];
        if ($variant === 'email')
            $configuration = ['AUTH_ALLOWED_USERS' => 'u@example.test', 'AUTH_ALLOWED_DOMAINS' => 'outside.test',
                'AUTH_MS_DOMAIN_TENANTS' => json_encode(['example.test' => SSO_TEST_TENANT_ID], JSON_THROW_ON_ERROR)];
        if ($variant === 'unrestricted')
            $configuration = [];
        if ($variant === 'two_customer_map')
            $configuration['AUTH_MS_DOMAIN_TENANTS'] = json_encode(['example.test' => SSO_TEST_TENANT_ID,
                'other.test' => '22222222-3333-4444-5555-666666666666'], JSON_THROW_ON_ERROR);
        resetSsoCase($configuration);
        $case = new SsoTestCase(UserIdentity::METHOD_AZURE_AD);
        $pending = $case->start();
        queueMicrosoft($case, $pending, $keys, [], $variant === 'upn_fallback' ? ['mail' => null] : []);
        if ($variant === 'unrestricted')
            $case->providerHttp->append(ssoJsonResponse(['issuer' => 'https://login.microsoftonline.com/'.SSO_TEST_TENANT_ID.'/v2.0',
                'jwks_uri' => 'https://login.microsoftonline.com/'.SSO_TEST_TENANT_ID.'/discovery/v2.0/keys']));
        $case->fixture->processCallback($case->request);
        $audit = $case->audit();
        requireSsoCheck(UserIdentity::singleton()->isAuthed() && $audit->email_assurance === 'microsoft_organization_attested'
            && $audit->graph_identity_validation === 'matched' && $audit->expected_tenant_id === SSO_TEST_TENANT_ID
            && $audit->microsoft_work_account_policy === 'member',
            'Valid Microsoft organizational authentication failed.');
        parse_str((string)$case->providerHttp->requests[0]->getBody(), $parameters);
        requireSsoCheck($parameters['code_verifier'] === $pending->pkceVerifier, 'Microsoft lost the PKCE verifier.');
        requireSsoCheck(count($case->graphHttp->requests) === 1
            && $case->graphHttp->requests[0]->getUri()->getPath() === '/v1.0/me'
            && str_contains((string)$case->graphHttp->requests[0]->getUri(), 'userType'), 'Graph did not request a complete /me profile.');
        requireSsoSanitization($case, $pending);
        if ($variant === 'domain')
        {
            $property = new ReflectionProperty(MicrosoftOpenIdProvider::class, 'metadataFetchedAt');
            $timestamps = $property->getValue($case->provider);
            foreach ($timestamps as $url => $timestamp)
                $timestamps[$url] = 0;
            $property->setValue($case->provider, $timestamps);
            $case->logs->clear();
            $pending = $case->start();
            queueMicrosoft($case, $pending, $keys);
            $case->fixture->processCallback($case->request);
            requireSsoCheck(count($case->providerHttp->requests) === 6 && UserIdentity::singleton()->isAuthed(),
                'Microsoft retained public metadata beyond its cache lifetime.');
        }
    }


    // Missing classification is accepted only after independent organizational evidence agrees.
    foreach (['idp_absent', 'idp_same_issuer', 'idp_legacy_sts', 'upn_case', 'upn_fallback',
        'missing_type_property', 'email_allowlist', 'unrestricted'] as $variant)
    {
        $configuration = ['AUTH_ALLOWED_DOMAINS' => 'example.test',
            'AUTH_MS_DOMAIN_TENANTS' => json_encode(['example.test' => SSO_TEST_TENANT_ID], JSON_THROW_ON_ERROR)];
        if ($variant === 'email_allowlist')
            $configuration += ['AUTH_ALLOWED_USERS' => 'u@example.test'];
        elseif ($variant === 'unrestricted')
            $configuration = [];
        resetSsoCase($configuration);
        $case = new SsoTestCase(UserIdentity::METHOD_AZURE_AD);
        $pending = $case->start();
        $claims = match ($variant) {
            'idp_same_issuer' => ['idp' => 'https://login.microsoftonline.com/'.SSO_TEST_TENANT_ID.'/v2.0'],
            'idp_legacy_sts' => ['idp' => 'https://sts.windows.net/'.strtoupper(SSO_TEST_TENANT_ID).'/'],
            default => [],
        };
        $profile = ['userType' => null];
        if ($variant === 'upn_case')
            $profile['userPrincipalName'] = 'U@EXAMPLE.TEST';
        elseif ($variant === 'upn_fallback')
            $profile['mail'] = null;
        queueMicrosoft($case, $pending, $keys, $claims, $profile);
        if ($variant === 'missing_type_property')
        {
            $case->graphHttp->reset();
            $case->graphHttp->append(ssoJsonResponse(['id' => SSO_TEST_OBJECT_ID, 'displayName' => 'Test User',
                'mail' => 'u@example.test', 'userPrincipalName' => 'u@example.test']));
        }
        elseif ($variant === 'unrestricted')
            $case->providerHttp->append(ssoJsonResponse(['issuer' => 'https://login.microsoftonline.com/'.SSO_TEST_TENANT_ID.'/v2.0',
                'jwks_uri' => 'https://login.microsoftonline.com/'.SSO_TEST_TENANT_ID.'/discovery/v2.0/keys']));
        $case->fixture->processCallback($case->request);
        $audit = $case->audit();
        requireSsoCheck(UserIdentity::singleton()->isAuthed() && $audit->account_type === null
            && $audit->microsoft_work_account_policy === 'missing_classification_accepted'
            && $audit->email_assurance === 'microsoft_organization_attested' && $audit->graph_identity_validation === 'matched'
            && $audit->expected_tenant_id === SSO_TEST_TENANT_ID && $audit->legacy_authorization === 'allowed',
            'Safe missing-classification work account was rejected or mislabeled: '.$variant);
        requireSsoCheck($audit->microsoft_identity_provider === ($claims['idp'] ?? null),
            'Signed identity-provider evidence was lost.');
        // The additional policy evidence is diagnostic metadata, preserved by ordinary session restoration.
        (new ReflectionProperty(UserIdentity::class, 'singelton'))->setValue(null, null);
        requireSsoCheck(UserIdentity::singleton()->getSsoObservation()?->workAccountPolicy === 'missing_classification_accepted'
            && UserIdentity::singleton()->getSsoObservation()?->accountType === null, 'Fallback metadata did not survive session restoration.');
        requireSsoSanitization($case, $pending);
    }

    // Reject guests, conflicting login names, external identity providers and malformed labels.
    // Even the fallback still requires the original signature, nonce, Graph ID, tenant and allowlists.
    foreach (['guest', 'unexpected_type', 'empty_type', 'control_type', 'upn_missing', 'upn_mismatch', 'guest_upn',
        'idp_live', 'idp_personal_tenant', 'idp_other_tenant', 'idp_lookalike_host', 'idp_query', 'idp_http',
        'idp_null', 'idp_array', 'idp_empty', 'missing_mapping', 'wrong_tenant', 'wrong_graph_id',
        'bad_signature', 'wrong_nonce', 'wrong_user', 'unrestricted_wrong_tenant'] as $variant)
    {
        $configuration = ['AUTH_ALLOWED_DOMAINS' => 'example.test',
            'AUTH_MS_DOMAIN_TENANTS' => json_encode(['example.test' => SSO_TEST_TENANT_ID], JSON_THROW_ON_ERROR)];
        if ($variant === 'missing_mapping')
            unset($configuration['AUTH_MS_DOMAIN_TENANTS']);
        elseif ($variant === 'wrong_tenant')
            $configuration['AUTH_MS_DOMAIN_TENANTS'] = json_encode(['example.test' => '22222222-3333-4444-5555-666666666666']);
        elseif ($variant === 'wrong_user')
            $configuration['AUTH_ALLOWED_USERS'] = 'someone@example.test';
        elseif ($variant === 'unrestricted_wrong_tenant')
            $configuration = [];
        resetSsoCase($configuration);
        $case = new SsoTestCase(UserIdentity::METHOD_AZURE_AD);
        $pending = $case->start();
        $claims = match ($variant) {
            'idp_live' => ['idp' => 'live.com'],
            'idp_personal_tenant' => ['idp' => 'https://sts.windows.net/'.MicrosoftOpenIdProvider::PERSONAL_TENANT_ID.'/'],
            'idp_other_tenant' => ['idp' => 'https://sts.windows.net/22222222-3333-4444-5555-666666666666/'],
            'idp_lookalike_host' => ['idp' => 'https://sts.windows.net.attacker.invalid/'.SSO_TEST_TENANT_ID.'/'],
            'idp_query' => ['idp' => 'https://sts.windows.net/'.SSO_TEST_TENANT_ID.'/?tenant=trusted'],
            'idp_http' => ['idp' => 'http://sts.windows.net/'.SSO_TEST_TENANT_ID.'/'],
            'idp_null' => ['idp' => null],
            'idp_array' => ['idp' => ['invalid']],
            'idp_empty' => ['idp' => ''],
            'bad_signature' => ['idp' => 'https://login.microsoftonline.com/'.SSO_TEST_TENANT_ID.'/v2.0'],
            'wrong_nonce' => ['nonce' => 'private-wrong-nonce',
                'idp' => 'https://login.microsoftonline.com/'.SSO_TEST_TENANT_ID.'/v2.0'],
            default => [],
        };
        $profile = match ($variant) {
            'guest' => ['userType' => 'Guest'],
            'unexpected_type' => ['userType' => 'Administrator'],
            'empty_type' => ['userType' => ''],
            'control_type' => ['userType' => "Guest\n"],
            'upn_missing' => ['userType' => null, 'userPrincipalName' => null],
            'upn_mismatch' => ['userType' => null, 'userPrincipalName' => 'someone@example.test'],
            'guest_upn' => ['userType' => null, 'mail' => 'u#eXt#@example.test', 'userPrincipalName' => 'u#eXt#@example.test'],
            'wrong_graph_id' => ['userType' => null, 'id' => 'bbbbbbbb-cccc-dddd-eeee-ffffffffffff'],
            default => ['userType' => null],
        };
        queueMicrosoft($case, $pending, $keys, $claims, $profile, $variant === 'bad_signature' ? 'bad_signature' : null);
        if ($variant === 'unrestricted_wrong_tenant')
            $case->providerHttp->append(ssoJsonResponse(['issuer' => 'https://login.microsoftonline.com/22222222-3333-4444-5555-666666666666/v2.0',
                'jwks_uri' => 'https://login.microsoftonline.com/22222222-3333-4444-5555-666666666666/discovery/v2.0/keys']));
        $audit = rejectSsoCase($case);
        if ($variant === 'wrong_user')
            requireSsoCheck($audit->microsoft_work_account_policy === 'missing_classification_accepted'
                && $audit->legacy_authorization === 'denied' && $audit->failure_stage === 'application authorization',
                'Classification fallback bypassed the application email allowlist.');
        else
            requireSsoCheck($audit->microsoft_work_account_policy !== 'missing_classification_accepted',
                'A rejected fallback was labeled accepted: '.$variant);
        if (in_array($variant, ['guest', 'unexpected_type', 'empty_type', 'control_type'], true))
            requireSsoCheck($audit->microsoft_work_account_policy === 'rejected_classification', 'Unexpected label became missing classification.');
        if (str_starts_with($variant, 'idp_'))
            requireSsoCheck($audit->microsoft_work_account_policy === 'missing_classification_identity_provider_rejected',
                'External or malformed identity provider was not rejected explicitly.');
        if (in_array($variant, ['bad_signature', 'wrong_nonce'], true))
            requireSsoCheck($audit->microsoft_identity_provider === null && count($case->graphHttp->requests) === 0,
                'Unvalidated identity-provider claims reached the fallback or its verified diagnostic field.');
        requireSsoSanitization($case, $pending);
    }

    foreach (['guest', 'wrong_graph_id', 'missing_mapping', 'wrong_tenant_for_domain', 'malformed_map',
        'map_array', 'invalid_map_value', 'personal_map', 'conflicting_map', 'invalid_tenant', 'wrong_issuer', 'wrong_audience',
        'expired', 'future', 'nonce', 'missing_nonce', 'missing_token', 'bad_signature', 'wrong_key_issuer',
        'missing_expiry', 'malformed_token', 'unsupported_algorithm', 'wrong_user', 'wrong_email_domain', 'unrestricted_wrong_domain_tenant'] as $variant)
    {
        $configuration = ['AUTH_ALLOWED_DOMAINS' => 'example.test',
            'AUTH_MS_DOMAIN_TENANTS' => json_encode(['example.test' => SSO_TEST_TENANT_ID], JSON_THROW_ON_ERROR)];
        if ($variant === 'missing_mapping')
            unset($configuration['AUTH_MS_DOMAIN_TENANTS']);
        elseif ($variant === 'wrong_tenant_for_domain')
            $configuration['AUTH_MS_DOMAIN_TENANTS'] = json_encode(['example.test' => '22222222-3333-4444-5555-666666666666',
                'other.test' => SSO_TEST_TENANT_ID], JSON_THROW_ON_ERROR);
        elseif ($variant === 'malformed_map')
            $configuration['AUTH_MS_DOMAIN_TENANTS'] = '{not-json';
        elseif ($variant === 'map_array')
            $configuration['AUTH_MS_DOMAIN_TENANTS'] = '[]';
        elseif ($variant === 'invalid_map_value')
            $configuration['AUTH_MS_DOMAIN_TENANTS'] = '{"example.test":42}';
        elseif ($variant === 'personal_map')
            $configuration['AUTH_MS_DOMAIN_TENANTS'] = json_encode(['example.test' => MicrosoftOpenIdProvider::PERSONAL_TENANT_ID]);
        elseif ($variant === 'conflicting_map')
            $configuration['AUTH_MS_DOMAIN_TENANTS'] = json_encode(['example.test' => SSO_TEST_TENANT_ID,
                'EXAMPLE.TEST' => '22222222-3333-4444-5555-666666666666']);
        elseif ($variant === 'wrong_user')
            $configuration['AUTH_ALLOWED_USERS'] = 'someone@example.test';
        elseif ($variant === 'unrestricted_wrong_domain_tenant')
            $configuration = [];
        resetSsoCase($configuration);
        $case = new SsoTestCase(UserIdentity::METHOD_AZURE_AD);
        $pending = $case->start();
        $changes = match ($variant) {
            'invalid_tenant' => ['tid' => '../../attacker'],
            'wrong_issuer' => ['iss' => 'https://attacker.invalid'],
            'wrong_audience' => ['aud' => 'another-client'],
            'expired' => ['iat' => time() - 100, 'nbf' => time() - 100, 'exp' => time() - 10],
            'future' => ['iat' => time() + 100],
            'nonce' => ['nonce' => 'private-wrong-nonce'],
            'missing_nonce' => ['nonce' => null],
            'missing_expiry' => ['exp' => null],
            default => [],
        };
        $profile = match ($variant) {
            'guest' => ['userType' => 'Guest'],
            'wrong_graph_id' => ['id' => 'bbbbbbbb-cccc-dddd-eeee-ffffffffffff'],
            'wrong_email_domain' => ['mail' => 'u@outside.test'],
            default => [],
        };
        queueMicrosoft($case, $pending, $keys, $changes, $profile,
            in_array($variant, ['missing_token', 'malformed_token'], true) ? 'private-malformed-token'
                : (in_array($variant, ['bad_signature', 'unsupported_algorithm'], true) ? $variant : null),
            $variant === 'wrong_key_issuer' ? ['issuer' => 'https://attacker.invalid'] : []);
        if ($variant === 'unrestricted_wrong_domain_tenant')
            $case->providerHttp->append(ssoJsonResponse(['issuer' => 'https://login.microsoftonline.com/22222222-3333-4444-5555-666666666666/v2.0',
                'jwks_uri' => 'https://login.microsoftonline.com/22222222-3333-4444-5555-666666666666/discovery/v2.0/keys']));
        rejectSsoCase($case);
        requireSsoSanitization($case, $pending);
    }

    // Personal-email compatibility never bypasses signature/nonce/state validation or application allowlists.
    foreach (['allowed', 'absent_evidence', 'malformed_evidence', 'token_email_mismatch', 'upn_fallback',
        'disabled', 'bad_signature', 'nonce', 'wrong_user', 'uncomparable_id'] as $variant)
    {
        resetSsoCase(['AUTH_MS_ALLOW_PERSONAL_ACCOUNTS' => $variant === 'disabled' ? 'false' : 'true']
            + ($variant === 'wrong_user' ? ['AUTH_ALLOWED_USERS' => 'someone@hotmail.com'] : []));
        $case = new SsoTestCase(UserIdentity::METHOD_AZURE_AD);
        $pending = $case->start();
        // This personal-account ID is fictional; only its GUID/short-ID relationship matters.
        $claims = ['tid' => MicrosoftOpenIdProvider::PERSONAL_TENANT_ID,
            'iss' => 'https://login.microsoftonline.com/'.MicrosoftOpenIdProvider::PERSONAL_TENANT_ID.'/v2.0',
            'oid' => '00000000-0000-0000-1234-56789abcdef0', 'email' => 'person@hotmail.com'];
        if ($variant === 'allowed')
            $claims += ['verified_primary_email' => 'person@hotmail.com',
                'verified_secondary_email' => ['other@outlook.com', 'person@hotmail.com'], 'xms_edov' => true];
        elseif ($variant === 'malformed_evidence')
            $claims += ['verified_primary_email' => ['invalid'], 'verified_secondary_email' => 42, 'xms_edov' => 'true'];
        elseif ($variant === 'nonce')
            $claims['nonce'] = 'private-wrong-nonce';
        elseif ($variant === 'token_email_mismatch')
            $claims['email'] = 'other@outlook.com';
        $profile = ['id' => $variant === 'uncomparable_id' ? 'unrelated-id' : '123456789abcdef0',
            'mail' => $variant === 'upn_fallback' ? null : 'person@hotmail.com', 'userPrincipalName' => 'person@hotmail.com', 'userType' => null];
        queueMicrosoft($case, $pending, $keys, $claims, $profile, $variant === 'bad_signature' ? 'bad_signature' : null);
        if (in_array($variant, ['disabled', 'bad_signature', 'nonce', 'wrong_user'], true))
        {
            $audit = rejectSsoCase($case);
            if ($variant === 'bad_signature')
                requireSsoCheck($audit->personal_account === null && count($case->graphHttp->requests) === 0,
                    'Unvalidated personal tenant selected the compatibility policy.');
        }
        else
        {
            $case->fixture->processCallback($case->request);
            $audit = $case->audit();
            requireSsoCheck(UserIdentity::singleton()->isAuthed() && $audit->personal_account === true
                && $audit->email_assurance === 'microsoft_personal_claimed_email'
                && $audit->enforcement === 'enforced_with_personal_email_exception', 'Personal email exception did not retain its explicit label.');
            requireSsoCheck($audit->graph_identity_validation === ($variant === 'uncomparable_id'
                ? 'not_comparable' : 'personal_id_format_difference'), 'Personal ID formats were treated as a security failure.');
            if ($variant === 'allowed')
                requireSsoCheck($audit->microsoft_verified_primary_email_matches_identity === true
                    && $audit->microsoft_verified_secondary_email_matches_identity === true
                    && $audit->microsoft_email_domain_owner_verified === true, 'Signed optional evidence was lost.');
            if ($variant === 'malformed_evidence')
                requireSsoCheck($audit->microsoft_email_evidence_status === 'malformed', 'Malformed optional evidence was not recorded.');
            if ($variant === 'token_email_mismatch')
                requireSsoCheck($audit->microsoft_token_email_matches_identity === false, 'Different token/Graph emails were not recorded.');
        }
        requireSsoSanitization($case, $pending);
    }


    // The common layer contains no Graph or Google profile decisions. Required endpoint failures
    // and unexpected metadata must reject authentication without following response-selected URLs.
    foreach ([UserIdentity::METHOD_GOOGLE, UserIdentity::METHOD_AZURE_AD] as $method)
    {
        foreach (['metadata_failure', 'metadata_redirect', 'untrusted_metadata', 'profile_failure'] as $variant)
        {
            resetSsoCase(['AUTH_ALLOWED_DOMAINS' => 'example.test',
                'AUTH_MS_DOMAIN_TENANTS' => json_encode(['example.test' => SSO_TEST_TENANT_ID])]);
            $case = new SsoTestCase($method);
            $pending = $case->start();
            if ($method === UserIdentity::METHOD_GOOGLE)
                queueGoogle($case, $pending, $keys);
            else
                queueMicrosoft($case, $pending, $keys);
            // Read the genuine token response from the fixture by constructing the same signed claims.
            $claims = ['aud' => SSO_TEST_CLIENT_ID, 'sub' => 'stable-sub', 'iat' => time() - 10,
                'exp' => time() + 3600, 'nonce' => $pending->nonce, 'email' => 'u@example.test', 'email_verified' => true, 'hd' => 'example.test'];
            if ($method === UserIdentity::METHOD_GOOGLE)
                $claims['iss'] = 'https://accounts.google.com';
            else
                $claims += ['iss' => 'https://login.microsoftonline.com/'.SSO_TEST_TENANT_ID.'/v2.0',
                    'ver' => '2.0', 'tid' => SSO_TEST_TENANT_ID, 'oid' => SSO_TEST_OBJECT_ID, 'nbf' => time() - 10];
            $case->providerHttp->reset();
            $case->providerHttp->append(ssoJsonResponse(['access_token' => 'private-access-token', 'token_type' => 'Bearer',
                'id_token' => JWT::encode($claims, $keys->pem, 'RS256', 'fixture-key')]));
            if ($variant === 'metadata_failure')
                $case->providerHttp->append(new Response(503, [], 'private-provider-message'));
            elseif ($variant === 'metadata_redirect')
                $case->providerHttp->append(new Response(302, ['Location' => 'https://attacker.invalid/keys']));
            elseif ($variant === 'untrusted_metadata')
                $case->providerHttp->append(ssoJsonResponse(['issuer' => 'https://attacker.invalid', 'jwks_uri' => 'https://attacker.invalid/keys']));
            else
            {
                if ($method === UserIdentity::METHOD_AZURE_AD)
                {
                    $case->providerHttp->append(ssoJsonResponse(['issuer' => 'https://login.microsoftonline.com/{tenantid}/v2.0',
                        'jwks_uri' => 'https://login.microsoftonline.com/common/discovery/v2.0/keys']));
                    $case->graphHttp->reset();
                    $case->graphHttp->append(ssoJsonResponse(['error' => ['code' => 'InvalidAuthenticationToken',
                        'message' => 'private-provider-message']], 401));
                }
                $case->providerHttp->append(ssoJsonResponse(['keys' => [$keys->jwk]]));
                if ($method === UserIdentity::METHOD_GOOGLE)
                    $case->providerHttp->append(ssoJsonResponse(['error' => 'invalid_grant', 'error_description' => 'private-provider-message'], 400));
            }
            rejectSsoCase($case);
            foreach ($case->providerHttp->requests as $providerRequest)
                requireSsoCheck($providerRequest->getUri()->getHost() !== 'attacker.invalid', 'Metadata selected an untrusted endpoint.');
            requireSsoSanitization($case, $pending);
        }
    }

    // Signing-key rotation refreshes Microsoft's fixed JWKS endpoint once, then validates normally.
    resetSsoCase(['AUTH_ALLOWED_DOMAINS' => 'example.test',
        'AUTH_MS_DOMAIN_TENANTS' => json_encode(['example.test' => SSO_TEST_TENANT_ID])]);
    $case = new SsoTestCase(UserIdentity::METHOD_AZURE_AD);
    $pending = $case->start();
    queueMicrosoft($case, $pending, $keys, [], [], null, ['kid' => 'previous-key']);
    $case->providerHttp->append(ssoJsonResponse(['keys' => [$keys->jwk]]));
    $case->fixture->processCallback($case->request);
    requireSsoCheck(UserIdentity::singleton()->isAuthed() && count($case->providerHttp->requests) === 4,
        'Microsoft signing-key rotation did not refresh once.');


    // Google refreshes an unknown signing key ID once while retaining its fixed key host.
    resetSsoCase();
    $case = new SsoTestCase(UserIdentity::METHOD_GOOGLE);
    $pending = $case->start();
    $claims = ['iss' => 'https://accounts.google.com', 'aud' => SSO_TEST_CLIENT_ID, 'sub' => 'stable-google-sub',
        'iat' => time() - 10, 'exp' => time() + 3600, 'nonce' => $pending->nonce,
        'email' => 'person@gmail.com', 'email_verified' => true];
    $case->providerHttp->append(ssoJsonResponse(['access_token' => 'private-access-token', 'token_type' => 'Bearer',
        'id_token' => JWT::encode($claims, $keys->pem, 'RS256', 'fixture-key')]),
        ssoJsonResponse(['keys' => [['kid' => 'previous-key'] + $keys->jwk]]),
        ssoJsonResponse(['keys' => [$keys->jwk]]),
        ssoJsonResponse(['sub' => 'stable-google-sub', 'name' => 'Test User']));
    $case->fixture->processCallback($case->request);
    requireSsoCheck(UserIdentity::singleton()->isAuthed() && count($case->providerHttp->requests) === 4,
        'Google signing-key rotation did not refresh once.');
    foreach ([1, 2] as $index)
    {
        requireSsoCheck((string)$case->providerHttp->requests[$index]->getUri() === 'https://www.googleapis.com/oauth2/v3/certs'
            && $case->providerHttp->requestOptions[$index]['allow_redirects'] === false
            && $case->providerHttp->requestOptions[$index]['verify'] === true,
            'Google key refresh lost its pinned endpoint or transport policy.');
    }

    // Old observation-only records remain inspectable, and malformed nullable fields stay harmless.
    $oldObservation = ['version' => 1, 'method' => UserIdentity::METHOD_GOOGLE, 'observedAt' => time(),
        'email' => 'person@gmail.com', 'identifierSource' => 'authenticated_userinfo',
        'idTokenValidation' => 'not_applicable', 'legacyAuthorization' => 'allowed'];
    requireSsoCheck(SsoObservation::fromSession($oldObservation)?->enforcement === 'observation_only',
        'Existing observation-only metadata lost its trust label.');
    $invalidObservation = $_SESSION[SsoObservation::SESSION_KEY];
    $invalidObservation['personalAccount'] = 'true';
    requireSsoCheck(SsoObservation::fromSession($invalidObservation) === null, 'Malformed optional booleans were coerced.');

    // Repeating a callback cannot redeem the code twice or damage the accepted session.
    resetSsoCase();
    $case = new SsoTestCase(UserIdentity::METHOD_GOOGLE);
    $pending = $case->start();
    queueGoogle($case, $pending, $keys);
    $case->fixture->processCallback($case->request);
    $requests = count($case->providerHttp->requests);
    $case->logs->clear();
    $audit = rejectSsoCase($case, true);
    requireSsoCheck($audit->state_validation === 'replayed' && $audit->login_id === $pending->loginId
        && $audit->authenticated_session_present === true && count($case->providerHttp->requests) === $requests,
        'Repeated callback was not rejected before another exchange.');

    // Existing sessions and database/development authentication retain their previous semantics.
    $expiry = $_SESSION['expiry'];
    $legacyToken = $_SESSION['token'];
    foreach ([null, ['version' => 999], 'malformed', $_SESSION[SsoObservation::SESSION_KEY]] as $metadata)
    {
        $_SESSION[SsoObservation::SESSION_KEY] = $metadata;
        (new ReflectionProperty(UserIdentity::class, 'singelton'))->setValue(null, null);
        requireSsoCheck(UserIdentity::singleton()->isAuthed() && $_SESSION['expiry'] === $expiry
            && $_SESSION['token'] === $legacyToken, 'Optional evidence changed session acceptance or expiry.');
    }
    Config::set('AUTH_ALLOWED_USERS', 'someone@example.test');
    (new ReflectionProperty(UserIdentity::class, 'singelton'))->setValue(null, null);
    requireSsoCheck(UserIdentity::singleton()->isAuthed(), 'Existing sessions acquired new allowlist checks.');
    $case->fixture->processLogout($case->request);
    requireSsoCheck(!UserIdentity::singleton()->isAuthed() && !isset($_SESSION[SsoObservation::SESSION_KEY]), 'Logout retained identity evidence.');
    resetSsoCase();
    $identity = UserIdentity::singleton();
    $identity->setIdentity('Test User', 'jiwan.ca', 'u@jiwan.ca', null, UserIdentity::METHOD_GOOGLE);
    requireSsoCheck($identity->isDeveloper(), 'Legacy developer helper changed.');
    $identity->setIdentity('Test User', 'example.test', 'u@example.test', null, UserIdentity::METHOD_DB, '42');
    requireSsoCheck($identity->isAuthed() && $identity->getDbId() === 42, 'Database authentication changed.');
    resetSsoCase(['ENV' => 'dev', 'LOGIN_BYPASS' => 'true']);
    requireSsoCheck(UserIdentity::singleton()->getMethod() === UserIdentity::METHOD_DEV_MODE, 'Development bypass changed.');

    resetSsoCase();
    $case = new SsoTestCase(UserIdentity::METHOD_GOOGLE);
    $pending = $case->start();
    queueGoogle($case, $pending, $keys);
    $fixture = new SsoCallbackFixture($case->provider, new Logger('failing-audit', [new FailingSsoAuditHandler()]));
    $fixture->processCallback($case->request);
    requireSsoCheck(UserIdentity::singleton()->isAuthed(), 'An unavailable audit sink denied valid authentication.');

    echo "SSO enforcement and observation checks passed.\n";
}
finally
{
    $_SESSION = [];
    session_destroy();
    restore_error_handler();
    ob_end_flush();
}
