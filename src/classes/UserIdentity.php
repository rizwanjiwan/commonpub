<?php


namespace rizwanjiwan\common\classes;


use Monolog\Logger;
use rizwanjiwan\common\classes\exceptions\AuthorizationException;
use Exception;
use rizwanjiwan\common\traits\SingeltonTrait;

class UserIdentity
{
    use SingeltonTrait;

    const METHOD_GOOGLE=1;
    const METHOD_AZURE_AD=2;
    const METHOD_DEV_MODE=3;
    const METHOD_DB=4;

    private ?string $name=null;
    private ?string $domain=null;
    private ?string $email=null;
    private ?string $picture=null;
    private ?string $secret=null;
    private bool $isAuthed=false;
    private ?int $method=null;
    private ?int $dbId=null;    //ony used in implementations that need an ID into a DB
    private Logger $log;
    /** @var SsoObservation|null Optional diagnostics; never consulted by authorization or role helpers. */
    private ?SsoObservation $ssoObservation = null;

    /**
     * Restore the existing signed session or development bypass, with optional SSO diagnostics.
     *
     * Missing diagnostic metadata does not change session acceptance or the twelve-hour lifetime.
     *
     * @throws Exception When the existing session, configuration, or logging initialization fails.
     */
    protected function __construct()
    {
        $this->log=LogManager::createLogger('Common');
        if(!isset($_SESSION))
        {
            try#avoid bad cookie values: https://stackoverflow.com/questions/32898857/session-start-issues-regarding-illegal-characters-empty-session-id-and-failed
            {
                session_start();
            }catch(Exception $e)
            {
                session_regenerate_id();
                session_start();//if it fails again, we're SOL...
            }
        }


        $this->secret=Config::get('AUTH_SECRET');
        //check if there is a session already set, validate it if it is
        if( is_array($_SESSION) &&
            (array_key_exists('name',$_SESSION))&&
            (array_key_exists('domain',$_SESSION))&&
            (array_key_exists('email',$_SESSION))&&
            (array_key_exists('picture',$_SESSION))&&
            (array_key_exists('expiry',$_SESSION))&&
            (array_key_exists('method',$_SESSION))&&
            (array_key_exists('token',$_SESSION)))
        {
            $this->log->debug('Found session variables for user ');
            $validToken=false;
            if((array_key_exists('dbId',$_SESSION)))
                $validToken=$this->validateToken($_SESSION['token'],$_SESSION['name'],$_SESSION['domain'],$_SESSION['email'],$_SESSION['expiry'],$_SESSION['dbId']);
            else
                $validToken=$this->validateToken($_SESSION['token'],$_SESSION['name'],$_SESSION['domain'],$_SESSION['email'],$_SESSION['expiry']);

            if((!$validToken)||
                ($_SESSION['expiry']<time()))
            {
                $this->log->info('Invalid token or expired: '. $_SESSION['email']);
                $this->clearIdentity();	//invalid or expired

            }
            else
            {	//valid, load from session
                $this->name=$_SESSION['name'];
                $this->domain=$_SESSION['domain'];
                $this->email=$_SESSION['email'];
                $this->picture=$_SESSION['picture'];
                $this->method=$_SESSION['method'];
                $observation = SsoObservation::fromSession($_SESSION[SsoObservation::SESSION_KEY] ?? null);
                if (($this->method === self::METHOD_GOOGLE || $this->method === self::METHOD_AZURE_AD)
                    && $observation !== null && $observation->method === $this->method
                    && $observation->email !== null && strtolower($observation->email) === strtolower($this->email))
                    $this->ssoObservation = $observation;
                if((array_key_exists('dbId',$_SESSION)))
                    $this->dbId=$_SESSION['dbId'];
                $this->isAuthed=true;
                $this->log->debug('User logged in by session:'.$this->email);
            }
        }
        elseif((strcmp(Config::get('ENV'),'dev')===0)&&(Config::getBool('LOGIN_BYPASS')===true))
        {//support dev mode
            $this->log->info('Dev mode ');
            try
            {
                $this->setIdentity('Developer Doe', 'doe.ca', 'developer@doe.ca', null, self::METHOD_DEV_MODE,null);
            }
            catch(AuthorizationException $e)
            {
                $this->clearIdentity();//clear everything just in case
            }
        }
        else
        {
            $this->clearIdentity();//clear everything just in case
        }
    }

    /**
     * Set the identity using the existing email-first, domain-second allowlist behavior.
     *
     * AUTH_ALLOWED_USERS takes precedence over AUTH_ALLOWED_DOMAINS. Missing
     * both permits every identity accepted by its login mechanism. SSO providers
     * validate before this method; optional observations never authorize a user.
     * @param string $name Name of the user.
     * @param string $domain Existing identity domain, normalized to lowercase.
     * @param string $email User's email, normalized to lowercase before allowlist matching.
     * @param string|null $picture URL of the user's picture.
     * @param int $method METHOD_* identifying the original login mechanism.
     * @param string|null $dbId Optional numeric database ID, stored using the existing integer property.
     * @return void The same twelve-hour session is created after successful authorization.
     * @throws AuthorizationException if there is an issue due to the user's access
     */
    public function setIdentity(string $name,string $domain, string $email,?string $picture,int $method,?string $dbId=null)
    {
        $this->log->info('Logged in by setIdentity: '.$email);
        //make sure they're from an allowed domain
        $domain=strtolower($domain);
        $email=strtolower($email);
        $name=ucwords(strtolower($name));
        $specificUsers=Config::getArray('AUTH_ALLOWED_USERS');
        $authDomains=Config::getArray('AUTH_ALLOWED_DOMAINS');


        if(($specificUsers!==false)&&(!in_array($email, $specificUsers)))//need to validate for specific users as well
            throw new AuthorizationException('Not Authorized user: '.$email);
        else if($specificUsers===false)//they didn't limit to specific users
        {
            if($authDomains!==false)//they provided a domain list
            {
                if(!in_array($domain, $authDomains))//check if the user's domain in the domian list
                    throw new AuthorizationException('Not Authorized domain: '.$email);
            }//otherwise, all domains are authorized
        }


        //all is good
        $this->ssoObservation = null;
        unset($_SESSION[SsoObservation::SESSION_KEY]);
        $this->isAuthed=true;
        $this->name=$name;
        $this->domain=$domain;
        $this->email=$email;
        $this->picture=$picture;
        $this->method=$method;
        $this->dbId=$dbId;
        $_SESSION['name']=$name;
        $_SESSION['domain']=$domain;
        $_SESSION['email']=$email;
        $_SESSION['picture']=$picture;
        $_SESSION['method']=$method;
        $_SESSION['expiry']=time()+(60*60*12);		//max duration
        if($this->dbId===null)
            $_SESSION['token']=$this->generateToken($name,$domain,$email,$_SESSION['expiry']);
        else
        {
            $_SESSION['dbId']=$dbId;
            $_SESSION['token']=$this->generateToken($name,$domain,$email,$_SESSION['expiry'],$dbId);
        }

    }

    /**
     * Clear the existing identity and its optional SSO diagnostic metadata.
     *
     * @return void Pending OAuth attempts are managed separately by AuthenticationTrait.
     */
    public function clearIdentity()
    {
        $this->log->debug('clearing identity');
        $this->isAuthed=false;
        $this->name=null;
        $this->domain=null;
        $this->email=null;
        $this->picture=null;
        $this->ssoObservation = null;
        unset($_SESSION[SsoObservation::SESSION_KEY]);
        unset($_SESSION['name']);
        unset($_SESSION['domain']);
        unset($_SESSION['email']);
        unset($_SESSION['picture']);
        unset($_SESSION['expiry']);
        unset($_SESSION['token']);
        unset($_SESSION['method']);
        if(is_array($_SESSION) && array_key_exists('dbId',$_SESSION)){
            unset($_SESSION['dbId']);
        }
    }

    /**
     * Take any number of string parameters and generates a secure token which can later be used to validate against the same parameters in the future
     * @param string[] $params order matters
     * @return string the token
     */
    private function generateToken(...$params):string
    {
        $string = implode('', $params);
        $string.=$this->secret;	//add something that the outside world doesn't have
        return password_hash($string,PASSWORD_BCRYPT);
    }
    /**
     * Validate a previously generated token
     * @param string $token the token to validate
     * @param string[] $params as sent to genreateToken. Order matters
     * @return boolean true if it's valid
     */
    private function validateToken(string $token,...$params):bool
    {
        $string = implode('', $params);
        $string.=$this->secret;	//add something that the outside world doesn't have
        return password_verify($string,$token);
    }

    public function isAuthed():bool
    {
        return $this->isAuthed;
    }
    /**
     * Preserve the application's existing domain-based developer helper after SSO validation.
     *
     * @return bool Existing domain comparison; this does not verify a provider role or membership.
     */
    public function isDeveloper():bool
    {
        return strcmp($this->getDomain(),'jiwan.ca')===0;
    }
    public function getName():?string
    {
        return $this->name;
    }
    /** @return string|null Legacy identity domain, which is an email suffix for the SSO callbacks. */
    public function getDomain():?string
    {
        return $this->domain;
    }
    public function getEmail():?string
    {
        return $this->email;
    }
    public function getPicture():?string
    {
        return $this->picture;
    }
    public function getMethod()
    {
        if($this->method!==null)
            return $this->method;
        return '';
    }
    public function getDbId():?int
    {
        return $this->dbId;
    }

    /**
     * Attach optional evidence only to the SSO identity that produced it.
     *
     * This method does not grant access, extend expiry, or change the legacy session token.
     *
     * @param SsoObservation $observation Successful callback's diagnostic record, without credentials.
     * @return void Inapplicable observations are ignored rather than affecting authentication.
     */
    public function setSsoObservation(SsoObservation $observation): void
    {
        if ($this->isAuthed && ($this->method === self::METHOD_GOOGLE || $this->method === self::METHOD_AZURE_AD)
            && $observation->method === $this->method && $observation->legacyAuthorization === 'allowed'
            && $observation->email !== null && strtolower($observation->email) === $this->email)
        {
            $this->ssoObservation = clone $observation;
            $_SESSION[SsoObservation::SESSION_KEY] = $observation->toSession();
        }
    }

    /**
     * Expose the last successful callback's optional diagnostics for inspection.
     *
     * Microsoft fields can contain unverified candidates; inspect identifierSource
     * and idTokenValidation before interpreting them. This is not a role API.
     *
     * @return SsoObservation|null Snapshot of diagnostic evidence, or null for existing/non-SSO sessions.
     */
    public function getSsoObservation(): ?SsoObservation
    {
        return $this->ssoObservation === null ? null : clone $this->ssoObservation;
    }

    /**
     * Get the method as a user friendly name
     */
    public function getMethodName():string
    {
        if($this->method===null)
            return 'Not logged in.';
        if($this->method===self::METHOD_GOOGLE)
            return 'Google';
        if($this->method===self::METHOD_AZURE_AD)
            return 'Office 365';
        if($this->method===self::METHOD_DEV_MODE)
            return 'DevMode';
        if($this->method===self::METHOD_DB)
            return 'DB';
        return 'Unknown';
    }


}
