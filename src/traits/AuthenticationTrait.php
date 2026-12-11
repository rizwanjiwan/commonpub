<?php


namespace rizwanjiwan\common\traits;


use Exception;
use Http\Promise\FulfilledPromise;
use Http\Promise\Promise;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GoogleUser;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Microsoft\Graph\GraphServiceClient;
use Microsoft\Kiota\Abstractions\Authentication\AccessTokenProvider;
use Microsoft\Kiota\Abstractions\Authentication\AllowedHostsValidator;
use Microsoft\Kiota\Abstractions\Authentication\BaseBearerTokenAuthenticationProvider;
use Microsoft\Graph\Generated\Users\Item\UserItemRequestBuilderGetQueryParameters;
use Microsoft\Graph\Generated\Users\Item\UserItemRequestBuilderGetRequestConfiguration;
use Microsoft\Graph\GraphRequestAdapter;
use Microsoft\Graph\Core\GraphClientFactory;
use Microsoft\Graph\Core\Middleware\GraphRetryHandler;
use Monolog\Logger;
use rizwanjiwan\common\classes\Config;
use rizwanjiwan\common\classes\exceptions\AuthorizationException;
use rizwanjiwan\common\classes\exceptions\RejectedAuthorizationCodeException;
use rizwanjiwan\common\classes\GoogleOpenIdProvider;
use rizwanjiwan\common\classes\LogManager;
use rizwanjiwan\common\classes\MicrosoftOpenIdProvider;
use rizwanjiwan\common\classes\PendingOAuthLogin;
use rizwanjiwan\common\classes\SsoObservation;
use rizwanjiwan\common\classes\UserIdentity;
use rizwanjiwan\common\web\Request;
use Throwable;

trait AuthenticationTrait
{
    private const SSO_DIAGNOSTIC_TIMEOUT_SECONDS = 2;

    /**
     * @var Logger
     */
    private Logger $log;

    /**
     * Create the production logger used by the shared login and diagnostic paths.
     * @throws Exception When the existing logger or its configuration cannot be initialized.
     */
    public function __construct()
    {
        $this->log=LogManager::createLogger('AuthTrait');
    }

    /** @return string Route key identifying the configured sign-in method. */
    public static function getRouteParamMethodName():string
    {
        return 'method';
    }
    /** @return string Route key containing the application's registered callback URI. */
    public static function getRouteParamCallbackName():string
    {
        return 'callback';
    }
    /**
     * Redirect to the existing provider and save optional browser-binding diagnostics.
     *
     * Production PKCE remains disabled. Saving state and requesting a nonce do
     * not enable new rejection conditions in the observation-only callback.
     *
     * @param Request $request Route parameters containing the sign-in method and registered callback URI.
     * @return void The provider authorization URL is sent as a Location header.
     * @throws Exception When the existing provider setup or authorization URL generation fails.
     */
    public function login(Request $request)
    {
        $routeParams=$request->routeParams;
        $provider=$this->createProvider($routeParams[self::getRouteParamMethodName()],$routeParams[self::getRouteParamCallbackName()]);
        $nonce = null;
        try
        {
            //gen random token to ensure MS auth comes back from the same source we're sending to
            if ((int)$routeParams[self::getRouteParamMethodName()] === UserIdentity::METHOD_AZURE_AD)
                $nonce = bin2hex(random_bytes(32));
        }
        catch (Throwable $e)
        {
            $this->logObservationSetupFailure($e);
        }
        $options = $nonce === null ? [] : ['nonce' => $nonce];
        $authorizationUrl = $provider->getAuthorizationUrl($options);
        try
        {
            //save this info on the user's session (on server side) before redirecting.
            if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent())
                session_start();
            $pending = new PendingOAuthLogin((int)$routeParams[self::getRouteParamMethodName()],
                $routeParams[self::getRouteParamCallbackName()], $provider->getState(), time(), $nonce, $provider->getPkceCode());
            $_SESSION[PendingOAuthLogin::SESSION_KEY] = $pending->toSession();
            $_SESSION['oauth2state'] = $pending->state;
        }
        catch (Throwable $e)
        {
            $this->logObservationSetupFailure($e);
        }
        header('Location: '.$authorizationUrl);
        $request->respondCustom();
    }

    /**
     * Clear the legacy identity and any pending diagnostic attempt on explicit logout.
     *
     * @param Request $request Application logout request.
     * @return void The browser must start a fresh login to gather further evidence.
     */
    protected function processLogout(Request $request)
    {
        $identity=UserIdentity::singleton();
        $identity->clearIdentity();
        unset($_SESSION[PendingOAuthLogin::SESSION_KEY], $_SESSION[PendingOAuthLogin::CONSUMED_STATE_KEY], $_SESSION['oauth2state']);
    }

    /**
     * Run the existing code exchange and allowlist decision, recording optional SSO evidence.
     *
     * State, ID-token, organization, and guest observations do not authorize or
     * reject anyone. Only the original provider lookup and UserIdentity rules decide.
     *
     * @param Request $request Callback request with the registered sign-in method and callback URL.
     * @return void The identity is available through UserIdentity after successful sign-in.
     * @throws RejectedAuthorizationCodeException When the provider requires a fresh sign-in code.
     * @throws AuthorizationException When the callback, configuration, or identity lookup fails.
     */
    protected function processCallback(Request $request)
    {
        $method = $request->routeParams[self::getRouteParamMethodName()] ?? null;
        $observation = new SsoObservation(is_numeric($method) ? (int)$method : 0);//logging
        if(array_key_exists('code',$_GET)===false)
        {
            $observation->failureStage = 'callback';
            $this->logSsoObservation($observation);
            throw new AuthorizationException('Bad callback. Are you sure you clicked the login button?');
        }
        $operation = 'provider setup';
        $pending = null;
        try
        {
            $callback = $request->routeParams[self::getRouteParamCallbackName()] ?? null;
            if ((!is_int($method) && !(is_string($method) && ctype_digit($method))) || !is_string($callback) || $callback === '')
                throw new AuthorizationException('Invalid callback configuration.');
            $provider = $this->createProvider($method, $callback);
            if ($provider === null)
                throw new AuthorizationException('Unsupported sign-in method.');

            $pending = $this->observeOAuthState((int)$method, $callback, $observation);
            // The verifier is restored only for supported test/future flows that actually sent PKCE.
            if ($pending !== null && $pending->pkceVerifier !== null && $observation->stateValidation === 'valid')
                $provider->setPkceCode($pending->pkceVerifier);

            $operation = 'authorization code exchange';
            try
            {
                $token = $provider->getAccessToken('authorization_code', ['code' => $_GET['code']]);
            }
            catch (IdentityProviderException $e)
            {
                // Only a structured rejection during this exchange calls for a fresh sign-in.
                $body = $e->getResponseBody();
                if (is_array($body) && ($body['error'] ?? null) === 'invalid_grant')
                    throw new RejectedAuthorizationCodeException('The sign-in code was rejected.');
                throw $e;
            }

            $operation = 'identity lookup';
            if ($method == UserIdentity::METHOD_GOOGLE)
            {
                $userGoogle = $provider->getResourceOwner($token);
                /**@var $userGoogle GoogleUser */
                try
                {
                    $observation->subject = SsoObservation::diagnosticString($userGoogle->getId());
                    $observation->identifierSource = 'authenticated_userinfo';
                    $observation->hostedDomain = SsoObservation::diagnosticString($userGoogle->getHostedDomain());
                    // Do not let weak return-type coercion turn a malformed string such as "false" into true.
                    $googleProfile = $userGoogle->toArray();
                    $verification = $googleProfile['email_verified'] ?? null;
                    $observation->emailVerified = is_bool($verification) ? $userGoogle->getEmailVerified() : null;
                    if ($verification !== null && !is_bool($verification))
                        $observation->diagnosticError = 'invalid_google_email_verification_type';
                }
                catch (Throwable $e)
                {
                    $observation->diagnosticError = $e::class;
                }
                $identity = UserIdentity::singleton();
                $observation->email = SsoObservation::diagnosticString($userGoogle->getEmail());
                $domain = $this->emailToDomain($userGoogle->getEmail());
                $observation->emailDomain = SsoObservation::diagnosticString($domain);
                $operation = 'legacy authorization';
                $observation->legacyAuthorization = 'denied';
                $identity->setIdentity(
                    $userGoogle->getName(),
                    $domain,
                    $userGoogle->getEmail(),
                    $userGoogle->getAvatar(),
                    UserIdentity::METHOD_GOOGLE);
                $observation->legacyAuthorization = 'allowed';
                $this->saveSsoObservation($identity, $observation);
                $request->respondCustom();
                return;
            } else if ($method == UserIdentity::METHOD_AZURE_AD)
            {
                $graph = $this->createGraphClient($token->getToken());

                $userAd = $graph->me()->get()->wait();
                $identity = UserIdentity::singleton();
                $email = $userAd->getMail() ?? $userAd->getUserPrincipalName();
                $observation->email = SsoObservation::diagnosticString($email);
                $domain = $this->emailToDomain($email);
                $observation->emailDomain = SsoObservation::diagnosticString($domain);
                try
                {
                    if ($provider instanceof MicrosoftOpenIdProvider)
                        $provider->observeIdToken($token, $pending, $observation);
                    else
                        $observation->idTokenValidation = 'observer_unavailable';
                    $observation->graphObjectId = SsoObservation::diagnosticString($userAd->getId());
                    $observation->userPrincipalName = SsoObservation::diagnosticString($userAd->getUserPrincipalName());
                    $this->observeMicrosoftAccountType($token->getToken(), $observation);
                }
                catch (Throwable $e)
                {
                    $observation->diagnosticError = $e::class;
                }
                $operation = 'legacy authorization';
                $observation->legacyAuthorization = 'denied';
                $identity->setIdentity(
                    $userAd->getDisplayName(),
                    $domain,
                    $email,
                    null,
                    UserIdentity::METHOD_AZURE_AD);
                $observation->legacyAuthorization = 'allowed';
                $this->saveSsoObservation($identity, $observation);
                $request->respondCustom();
                return;
            }
            throw new AuthorizationException('Unsupported identity lookup method.');
        }
        catch (RejectedAuthorizationCodeException $e)
        {
            $observation->failureStage = $operation;
            $this->log->info('OAuth provider '.(int)$method.' rejected the sign-in code (invalid_grant).');
            throw $e;
        }
        catch (Exception $e)
        {
            $observation->failureStage = $operation;
            // Provider messages and response bodies can contain credentials or user details.
            $providerId = is_numeric($method) ? (string)(int)$method : 'unknown';
            $message = 'OAuth provider '.$providerId.' failed during '.$operation.' ('.$e::class.').';
            $this->log->error($message);
            throw new AuthorizationException($message);
        }
        finally
        {
            $this->logSsoObservation($observation);
        }
    }

    /**
     * Consume one pending attempt and classify its state without rejecting the callback.
     *
     * @param int $method Method from the registered callback route.
     * @param string $callback Registered callback URI.
     * @param SsoObservation $observation Record receiving the state category.
     * @return PendingOAuthLogin|null Consumed attempt, including its optional Microsoft nonce.
     */
    private function observeOAuthState(int $method, string $callback, SsoObservation $observation): ?PendingOAuthLogin
    {
        try
        {
            if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent())
                session_start();
            $data = $_SESSION[PendingOAuthLogin::SESSION_KEY] ?? null;
            $pending = PendingOAuthLogin::fromSession($data);
            $returnedState = $_GET['state'] ?? null;
            unset($_SESSION[PendingOAuthLogin::SESSION_KEY], $_SESSION['oauth2state']);
            if ($pending !== null)
            {
                $observation->stateValidation = $pending->classifyState($returnedState, $method, $callback);
                $observation->pkce = $pending->pkceVerifier === null ? 'disabled' : 'prepared';
                $_SESSION[PendingOAuthLogin::CONSUMED_STATE_KEY] = hash('sha256', $pending->state);
            }
            else
            {
                $observation->stateValidation = $data === null ? 'missing_pending' : 'malformed_pending';
                if ($returnedState === null)
                    $observation->stateValidation = 'missing';
                elseif (!is_string($returnedState) || $returnedState === '' || strlen($returnedState) > PendingOAuthLogin::MAX_STATE_LENGTH
                    || preg_match('/[\x00-\x1f\x7f]/', $returnedState) !== 0)
                    $observation->stateValidation = 'malformed';
                elseif (is_string($_SESSION[PendingOAuthLogin::CONSUMED_STATE_KEY] ?? null)
                    && hash_equals($_SESSION[PendingOAuthLogin::CONSUMED_STATE_KEY], hash('sha256', $returnedState)))
                    $observation->stateValidation = 'replayed';
            }
            return $pending;
        }
        catch (Throwable $e)
        {
            $observation->stateValidation = 'observation_failed';
            $observation->diagnosticError = $e::class;
            return null;
        }
    }

    /**
     * Retrieve optional Graph classification separately from the existing required profile lookup.
     *
     * @param string $accessToken Opaque Graph bearer credential; never logged or decoded.
     * @param SsoObservation $observation Record receiving account type and identity binding results.
     * @return void Transport, permission, and missing-field failures remain diagnostic only.
     */
    private function observeMicrosoftAccountType(string $accessToken, SsoObservation $observation): void
    {
        $observation->graphIdentityValidation = 'classification_unavailable';
        try
        {
            $configuration = new UserItemRequestBuilderGetRequestConfiguration(null, null,
                new UserItemRequestBuilderGetQueryParameters(null, ['id', 'userType']));
            $user = $this->createGraphClient($accessToken, true)->me()->get($configuration)->wait();
            if ($user !== null)
            {
                $observation->accountType = SsoObservation::diagnosticString($user->getUserType());
                $classificationId = SsoObservation::diagnosticString($user->getId());
                $observation->graphIdentityValidation = 'id_token_unverified';
                if ($observation->idTokenValidation === 'valid')
                {
                    $observation->graphIdentityValidation = 'mismatch';
                    if ($observation->objectId !== null && $observation->graphObjectId !== null && $classificationId !== null
                        && strcasecmp($observation->objectId, $observation->graphObjectId) === 0
                        && strcasecmp($observation->objectId, $classificationId) === 0)
                        $observation->graphIdentityValidation = 'matched';
                }
            }
        }
        catch (Throwable $e)
        {
            $observation->diagnosticError = $e::class;
        }
    }

    /**
     * Attempt session renewal and attach optional evidence after legacy authorization succeeded.
     *
     * @param UserIdentity $identity Existing identity already accepted by the original allowlists.
     * @param SsoObservation $observation Evidence to save without changing expiry or the legacy token.
     * @return void Renewal or metadata-storage failures do not reverse a successful login.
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
     * Write one searchable audit event even with the existing context-free file formatter.
     *
     * @param SsoObservation $observation Safe metadata accumulated by the callback.
     * @return void An unavailable audit sink cannot change the existing login decision.
     */
    private function logSsoObservation(SsoObservation $observation): void
    {
        try
        {
            $this->log->info('SSO observation: '.json_encode($observation->toLog(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        catch (Throwable $e)
        {
            // Telemetry is best effort during this rollout, including failures in the logger itself.
        }
    }

    /**
     * Report optional login-setup failures without exposing their messages or blocking redirect.
     *
     * @param Throwable $error Failure while preparing browser-binding diagnostics.
     * @return void The original authorization request can still proceed.
     */
    private function logObservationSetupFailure(Throwable $error): void
    {
        try
        {
            $this->log->warning('SSO observation setup failed ('.$error::class.'); enforcement=observation_only.');
        }
        catch (Throwable $e)
        {
            // A diagnostic failure must not become a new reason to reject an existing login.
        }
    }

    /**
     * Get the domain part of an email address
     * @param $email ?string email
     * @return string the domain part of the email
     * @throws AuthorizationException on invalid email
     */
    private function emailToDomain(?string $email):string
    {
        if(($email===null)||(strlen($email)===0)||(!str_contains($email, '@')))
            throw new AuthorizationException('Invalid email "'.$email.'" ');
        $parts=explode('@',$email);
        return $parts[1];
    }

    /**
     * Create the established Graph client, optionally bounding an enrichment-only request.
     *
     * @param string $accessToken Existing opaque Graph credential.
     * @param bool $diagnostic Whether to use short timeouts for optional classification only.
     * @return GraphServiceClient SDK client using the existing token and global Graph host.
     */
    private function createGraphClient(string $accessToken, bool $diagnostic = false): GraphServiceClient
    {
        $accessTokenProvider = new class($accessToken) implements AccessTokenProvider {
            private AllowedHostsValidator $allowedHostsValidator;
            private string $accessToken;

            /** @param string $accessToken Opaque credential restricted to the Graph host. */
            public function __construct(string $accessToken)
            {
                $this->accessToken = $accessToken;
                $this->allowedHostsValidator = new AllowedHostsValidator(['graph.microsoft.com']);
            }

            /**
             * Supply the existing credential through the SDK's bearer authentication provider.
             * @param string $url Graph request URL checked by the surrounding authentication provider.
             * @param array<string, mixed> $additionalAuthenticationContext Optional SDK authentication context.
             * @return Promise Already-resolved promise containing the opaque credential.
             */
            public function getAuthorizationTokenAsync(string $url, array $additionalAuthenticationContext = []): Promise
            {
                return new FulfilledPromise($this->accessToken);
            }

            /** @return AllowedHostsValidator Host restriction used before attaching the credential. */
            public function getAllowedHostsValidator(): AllowedHostsValidator
            {
                return $this->allowedHostsValidator;
            }
        };

        $authenticationProvider = new BaseBearerTokenAuthenticationProvider($accessTokenProvider);
        if ($diagnostic)
        {
            // Preserve the SDK middleware that rewrites its internal /users/me placeholder.
            // Enrichment has no retries, so an outage cannot add long retry delays to login.
            $handlerStack = GraphClientFactory::getDefaultHandlerStack();
            $handlerStack->remove(GraphRetryHandler::HANDLER_NAME);
            return GraphServiceClient::createWithRequestAdapter(new GraphRequestAdapter($authenticationProvider,
                GraphClientFactory::createWithConfig(['handler' => $handlerStack,
                    'timeout' => self::SSO_DIAGNOSTIC_TIMEOUT_SECONDS, 'connect_timeout' => 1, 'allow_redirects' => false])));
        }
        return GraphServiceClient::createWithAuthenticationProvider($authenticationProvider);
    }

    /**
     * Build the existing providers with production PKCE disabled during observation-only rollout.
     *
     * @param int $method UserIdentity::METHOD_* from the registered route.
     * @param string $callback Registered provider callback URI.
     * @return AbstractProvider|null Null if the method isn't valid
     * @throws Exception When existing provider configuration or initialization fails.
     */
    private function createProvider(int $method,string $callback):?AbstractProvider
    {
        $provider=null;
        if($method===UserIdentity::METHOD_GOOGLE)
        {
            $this->log->info('Creating Google OpenID Provider');
            $provider = new GoogleOpenIdProvider(array(
                'clientId'     => Config::get('OAUTH_GOOGLE_CLIENT_ID'),
                'clientSecret' => Config::get('OAUTH_GOOGLE_CLIENT_SECRET'),
                'redirectUri'  => $callback,
            ));
        }
        elseif($method===UserIdentity::METHOD_AZURE_AD)
            $provider = new MicrosoftOpenIdProvider(array(
                'clientId'                => Config::get('OAUTH_MS_CLIENT_ID'),
                'clientSecret'            => Config::get('OAUTH_MS_CLIENT_SECRET'),
                'redirectUri'             => $callback,
                'urlAuthorize'            => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
                'urlAccessToken'          => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
                'urlResourceOwnerDetails' => '',
                'scopes'                  => 'openid profile offline_access User.Read'
            ));
        return $provider;
    }
}
