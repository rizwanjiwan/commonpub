<?php

namespace rizwanjiwan\common\traits;

use League\OAuth2\Client\Provider\AbstractProvider;
use Monolog\Logger;
use rizwanjiwan\common\classes\exceptions\AuthorizationException;
use rizwanjiwan\common\classes\exceptions\RejectedAuthorizationCodeException;
use rizwanjiwan\common\classes\GoogleOpenIdProvider;
use rizwanjiwan\common\classes\LogManager;
use rizwanjiwan\common\classes\MicrosoftOpenIdProvider;
use rizwanjiwan\common\classes\PendingOAuthLogin;
use rizwanjiwan\common\classes\SsoObservation;
use rizwanjiwan\common\classes\UserIdentity;
use rizwanjiwan\common\interfaces\SsoProvider;
use rizwanjiwan\common\web\Request;
use Throwable;

/** Shared browser binding and application authorization; identity rules belong to each provider. */
trait AuthenticationTrait
{
    private Logger $log;

    /**
     * Create the existing production authentication logger.
     * @throws \Exception When logging configuration cannot be initialized.
     */
    public function __construct()
    {
        $this->log = LogManager::createLogger('AuthTrait');
    }

    /** @return string Route parameter naming the configured UserIdentity sign-in method. */
    public static function getRouteParamMethodName(): string
    {
        return 'method';
    }

    /** @return string Route parameter containing the registered provider callback URI. */
    public static function getRouteParamCallbackName(): string
    {
        return 'callback';
    }

    /**
     * Save browser binding before redirecting to the provider's authorization endpoint.
     * @param Request $request Application route with the provider method and registered callback.
     * @return void Sends the provider redirect with state, nonce and S256 PKCE.
     * @throws AuthorizationException When a secure pending attempt cannot be saved.
     */
    public function login(Request $request)
    {
        try
        {
            if (session_status() !== PHP_SESSION_ACTIVE && !session_start())
                throw new AuthorizationException('The sign-in session could not be started.');
            $method = $request->routeParams[self::getRouteParamMethodName()] ?? null;
            $callback = $request->routeParams[self::getRouteParamCallbackName()] ?? null;
            if ((!is_int($method) && !(is_string($method) && ctype_digit($method))) || !is_string($callback) || $callback === '')
                throw new AuthorizationException('Invalid sign-in configuration.');
            $provider = $this->createProvider((int)$method, $callback);
            if (!$provider instanceof SsoProvider)
                throw new AuthorizationException('Unsupported sign-in method.');
            $nonce = bin2hex(random_bytes(32));
            $url = $provider->getAuthorizationUrl(['nonce' => $nonce]);
            $pending = new PendingOAuthLogin((int)$method, $callback, $provider->getState(), time(), $nonce,
                $provider->getPkceCode(), bin2hex(random_bytes(16)));
            if ($pending->pkceVerifier === null)
                throw new AuthorizationException('The provider did not prepare a secure sign-in attempt.');
            $_SESSION[PendingOAuthLogin::SESSION_KEY] = $pending->toSession();
            $_SESSION['oauth2state'] = $pending->state;
            // This ID is random and independent of the state, nonce, code and session cookie.
            try
            {
                $this->log->info('SSO login started: login_id='.$pending->loginId.' provider='.(int)$method.'.');
            }
            catch (Throwable $e)
            {
                // The independent diagnostic ID is useful, but an audit sink cannot gate sign-in.
            }
            header('Location: '.$url);
            $request->respondCustom();
        }
        catch (Throwable $e)
        {
            $this->log->error('SSO login setup failed ('.$e::class.').');
            throw new AuthorizationException('Sign-in could not be started. Please try again.');
        }
    }

    /**
     * Clear the identity and pending browser binding on explicit logout.
     * @param Request $request Application logout request.
     * @return void The application supplies its normal post-logout redirect.
     */
    protected function processLogout(Request $request)
    {
        UserIdentity::singleton()->clearIdentity();
        unset($_SESSION[PendingOAuthLogin::SESSION_KEY], $_SESSION[PendingOAuthLogin::CONSUMED_STATE_KEY],
            $_SESSION[PendingOAuthLogin::CONSUMED_LOGIN_ID_KEY], $_SESSION['oauth2state']);
    }

    /**
     * Require browser-bound provider authentication, then apply the existing application allowlists.
     * @param Request $request Registered callback route with method and exact redirect URI.
     * @return void Saves the existing twelve-hour identity after all required checks succeed.
     * @throws RejectedAuthorizationCodeException When the provider requires a fresh sign-in code.
     * @throws AuthorizationException When binding, provider authentication or application policy fails.
     */
    protected function processCallback(Request $request)
    {
        $method = $request->routeParams[self::getRouteParamMethodName()] ?? null;
        $observation = new SsoObservation(is_numeric($method) ? (int)$method : 0);
        $observation->failureStage = 'callback';
        try
        {
            $observation->requestId = bin2hex(random_bytes(16));
            if (session_status() !== PHP_SESSION_ACTIVE && !session_start())
                throw new AuthorizationException('The sign-in session could not be started.');
            $identity = UserIdentity::singleton();
            $observation->authenticatedSessionPresent = $identity->isAuthed();
            if (!is_string($_GET['code'] ?? null) || $_GET['code'] === '' || strlen($_GET['code']) > 32768)
                throw new AuthorizationException('Bad callback. Are you sure you clicked the login button?');
            $callback = $request->routeParams[self::getRouteParamCallbackName()] ?? null;
            if ((!is_int($method) && !(is_string($method) && ctype_digit($method))) || !is_string($callback) || $callback === '')
                throw new AuthorizationException('Invalid callback configuration.');
            $provider = $this->createProvider((int)$method, $callback);
            if (!$provider instanceof SsoProvider)
                throw new AuthorizationException('Unsupported sign-in method.');
            $observation->failureStage = 'state validation';
            $pending = $this->consumePendingLogin((int)$method, $callback, $observation);
            $result = $provider->authenticate($_GET['code'], $pending, $observation);
            $observation->failureStage = 'application authorization';
            $observation->legacyAuthorization = 'denied';
            $identity->setIdentity($result->name, $result->domain, $result->email, $result->picture, $result->method);
            $observation->legacyAuthorization = 'allowed';
            $observation->failureStage = null;
            $this->saveSsoObservation($identity, $observation);
            $request->respondCustom();
        }
        catch (RejectedAuthorizationCodeException $e)
        {
            $this->log->info('OAuth provider '.(int)$method.' rejected the sign-in code (invalid_grant).');
            throw $e;
        }
        catch (Throwable $e)
        {
            // Exception messages and previous exceptions may expose provider bodies or credentials.
            $observation->diagnosticError = $e::class;
            $this->log->warning('SSO callback failed during '.$observation->failureStage.' ('.$e::class.').');
            if ($e instanceof AuthorizationException)
                throw $e;
            throw new AuthorizationException('Sign-in could not be verified. Please start a fresh sign-in.');
        }
        finally
        {
            $this->logSsoObservation($observation);
        }
    }

    /**
     * Consume one attempt and reject mismatched, expired, missing or replayed browser state.
     * @param int $method Method from the registered application route.
     * @param string $callback Exact registered callback URI.
     * @param SsoObservation $observation Safe binding category and independent login ID.
     * @return PendingOAuthLogin Valid state with the required nonce and S256 verifier.
     * @throws AuthorizationException Before any token exchange when browser binding is invalid.
     */
    private function consumePendingLogin(int $method, string $callback, SsoObservation $observation): PendingOAuthLogin
    {
        $data = $_SESSION[PendingOAuthLogin::SESSION_KEY] ?? null;
        $pending = PendingOAuthLogin::fromSession($data);
        $state = $_GET['state'] ?? null;
        unset($_SESSION[PendingOAuthLogin::SESSION_KEY], $_SESSION['oauth2state']);
        if ($pending !== null)
        {
            $observation->loginId = $pending->loginId;
            $observation->stateValidation = $pending->classifyState($state, $method, $callback);
            $_SESSION[PendingOAuthLogin::CONSUMED_STATE_KEY] = hash('sha256', $pending->state);
            $_SESSION[PendingOAuthLogin::CONSUMED_LOGIN_ID_KEY] = $pending->loginId;
        }
        else
        {
            $observation->stateValidation = $data === null ? 'missing_pending' : 'malformed_pending';
            if ($state === null)
                $observation->stateValidation = 'missing';
            elseif (!is_string($state) || $state === '' || strlen($state) > PendingOAuthLogin::MAX_STATE_LENGTH
                || preg_match('/[\\x00-\\x1f\\x7f]/', $state) !== 0)
                $observation->stateValidation = 'malformed';
            elseif (is_string($_SESSION[PendingOAuthLogin::CONSUMED_STATE_KEY] ?? null)
                && hash_equals($_SESSION[PendingOAuthLogin::CONSUMED_STATE_KEY], hash('sha256', $state)))
            {
                $observation->stateValidation = 'replayed';
                $observation->loginId = SsoObservation::diagnosticString($_SESSION[PendingOAuthLogin::CONSUMED_LOGIN_ID_KEY] ?? null);
            }
        }
        if ($pending === null || $observation->stateValidation !== 'valid')
            throw new AuthorizationException('The sign-in attempt is missing, expired or already used. Please sign in again.');
        $observation->pkce = 'missing';
        if ($pending->pkceVerifier === null || preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $pending->pkceVerifier) !== 1
            || $pending->nonce === null || $pending->nonce === '' || strlen($pending->nonce) > 512)
            throw new AuthorizationException('The sign-in attempt is incomplete. Please sign in again.');
        $observation->pkce = 'prepared';
        return $pending;
    }

    /**
     * Renew the session ID and attach optional diagnostics without changing its lifetime.
     * @param UserIdentity $identity Provider-authenticated identity accepted by the existing allowlists.
     * @param SsoObservation $observation Credential-free evidence to save with the identity.
     * @return void Optional diagnostic persistence cannot reverse an accepted login.
     */
    private function saveSsoObservation(UserIdentity $identity, SsoObservation $observation): void
    {
        try
        {
            $observation->sessionRenewal = 'inactive';
            if (session_status() === PHP_SESSION_ACTIVE)
            {
                $observation->sessionRenewal = 'headers_sent';
                if (!headers_sent())
                    $observation->sessionRenewal = session_regenerate_id(true) ? 'renewed' : 'failed';
            }
            $identity->setSsoObservation($observation);
        }
        catch (Throwable $e)
        {
            $observation->diagnosticError = $e::class;
            $observation->sessionRenewal = 'failed';
        }
    }

    /**
     * Write exactly one searchable callback event using the existing message-only formatter.
     * @param SsoObservation $observation Safe accumulated results, including failure evidence.
     * @return void An unavailable audit sink cannot change the authentication result.
     */
    private function logSsoObservation(SsoObservation $observation): void
    {
        try
        {
            $this->log->info('SSO observation: '.json_encode($observation->toLog(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        catch (Throwable $e)
        {
            // Best-effort logging is separate from the required authentication checks.
        }
    }

    /**
     * Select a provider; credentials, endpoints, scopes and identity policies remain provider-owned.
     * @param int $method UserIdentity method from the application route.
     * @param string $callback Registered provider redirect URI.
     * @return AbstractProvider|null Null for unsupported methods.
     * @throws \Exception When provider configuration cannot be initialized.
     */
    private function createProvider(int $method, string $callback): ?AbstractProvider
    {
        return match ($method) {
            UserIdentity::METHOD_GOOGLE => GoogleOpenIdProvider::fromConfig($callback),
            UserIdentity::METHOD_AZURE_AD => MicrosoftOpenIdProvider::fromConfig($callback),
            default => null,
        };
    }
}
