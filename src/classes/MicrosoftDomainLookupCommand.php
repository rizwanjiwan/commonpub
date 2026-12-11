<?php

namespace rizwanjiwan\common\classes;

use GuzzleHttp\ClientInterface;
use InvalidArgumentException;
use Monolog\Logger;
use RuntimeException;
use Throwable;

/**
 * Resolve customer domains to public Microsoft directory IDs for manual review.
 *
 * Output is a domain-to-tenant JSON map. This maintenance command never changes
 * application configuration, signs anyone in, or approves a discovered directory.
 */
final class MicrosoftDomainLookupCommand
{
    private const TENANT_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';
    private const COMPARE_PREFIX = '--compare=';
    private const USAGE = "Usage: php scripts/resolve-microsoft-domains.php [--compare=FILE] DOMAIN [DOMAIN ...]\n"
        ."Prints a proposed JSON domain-to-tenant map; never writes configuration.\n"
        ."Exit codes: 0 = resolved/unchanged, 1 = invalid input or lookup failure, 2 = mapping changed.\n";

    private MicrosoftOpenIdProvider $provider;
    private Logger $log;
    /** @var resource Output stream kept separate from the logger's diagnostic stream. */
    private mixed $output;

    /**
     * Bind the HTTP client, production-style logger, and JSON output stream.
     *
     * @param ClientInterface $httpClient Existing Guzzle-compatible HTTP transport.
     * @param Logger $log Logger configured to write diagnostics to stderr, not JSON stdout.
     * @param resource $output Writable stream receiving JSON or help text.
     * @throws InvalidArgumentException When the supplied output is not a stream resource.
     */
    public function __construct(ClientInterface $httpClient, Logger $log, mixed $output)
    {
        if (!is_resource($output) || get_resource_type($output) !== 'stream')
            throw new InvalidArgumentException('Microsoft domain lookup requires an output stream.');
        $this->provider = new MicrosoftOpenIdProvider([], ['httpClient' => $httpClient, 'log' => $log]);
        $this->log = $log;
        $this->output = $output;
    }

    /**
     * Resolve every requested domain and optionally compare the complete reviewed map.
     *
     * A failed lookup produces no JSON, so a partial result cannot be mistaken
     * for a complete replacement. Changed mappings are printed for review with
     * exit code 2. The supplied comparison file is read only and remains untouched.
     *
     * @param string[] $arguments CLI arguments excluding the script name.
     * @return int Zero for success, one for errors, or two for a changed comparison map.
     */
    public function run(array $arguments): int
    {
        try
        {
            $domains = [];
            $comparePath = null;
            foreach ($arguments as $argument)
            {
                if ($argument === '--help')
                {
                    fwrite($this->output, self::USAGE);
                    return 0;
                }
                if (str_starts_with($argument, self::COMPARE_PREFIX))
                {
                    if ($comparePath !== null || strlen($argument) === strlen(self::COMPARE_PREFIX))
                        throw new InvalidArgumentException('Supply --compare=FILE once, with a nonempty filename.');
                    $comparePath = substr($argument, strlen(self::COMPARE_PREFIX));
                }
                elseif (str_starts_with($argument, '-'))
                    throw new InvalidArgumentException('Unknown option. Use --help for supported arguments.');
                else
                    $domains[$this->normalizeDomain($argument)] = true;
            }
            if ($domains === [])
                throw new InvalidArgumentException('Supply at least one customer domain. Use --help for usage.');

            $previous = [];
            if ($comparePath !== null)
            {
                if (!is_file($comparePath) || !is_readable($comparePath))
                    throw new InvalidArgumentException('The comparison JSON file is not readable.');
                $contents = file_get_contents($comparePath);
                if ($contents === false)
                    throw new InvalidArgumentException('The comparison JSON file could not be read.');
                $document = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
                if (!$document instanceof \stdClass)
                    throw new InvalidArgumentException('The comparison file must contain a JSON domain-to-tenant object.');
                foreach ($document as $domain => $tenantId)
                {
                    $normalized = $this->normalizeDomain((string)$domain);
                    if (isset($previous[$normalized]) || !is_string($tenantId)
                        || preg_match(self::TENANT_PATTERN, $tenantId) !== 1)
                        throw new InvalidArgumentException('The comparison file contains duplicate domains or invalid tenant IDs.');
                    $previous[$normalized] = strtolower($tenantId);
                }
            }

            $mappings = [];
            $failed = false;
            ksort($domains);
            foreach ($domains as $domain => $requested)
            {
                try
                {
                    $mappings[$domain] = $this->provider->resolveDomainTenant($domain);
                    $this->log->info('Resolved Microsoft domain '.$domain.' to tenant '.$mappings[$domain].'.');
                }
                catch (Throwable $e)
                {
                    $failed = true;
                    $this->log->error('Microsoft lookup failed for '.$domain.' ('.$e::class.').');
                }
            }
            if ($failed)
            {
                $this->log->error('No JSON was emitted because at least one requested domain could not be resolved.');
                return 1;
            }

            $changed = false;
            if ($comparePath !== null)
            {
                foreach ($mappings as $domain => $tenantId)
                {
                    if (!isset($previous[$domain]))
                    {
                        $changed = true;
                        $this->log->warning('New domain mapping: '.$domain.' -> '.$tenantId.'.');
                    }
                    elseif ($previous[$domain] !== $tenantId)
                    {
                        $changed = true;
                        $this->log->warning('Changed domain mapping: '.$domain.' was '.$previous[$domain].'; Microsoft now returns '.$tenantId.'.');
                    }
                }
                foreach ($previous as $domain => $tenantId)
                {
                    if (!isset($mappings[$domain]))
                    {
                        $changed = true;
                        $this->log->warning('Removed from proposed map: '.$domain.' -> '.$tenantId.'.');
                    }
                }
            }
            $json = json_encode((object)$mappings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
            if (fwrite($this->output, $json) !== strlen($json))
                throw new RuntimeException('The proposed mapping could not be written completely.');
            return $changed ? 2 : 0;
        }
        catch (Throwable $e)
        {
            // Parser errors are actionable without printing file contents, HTTP bodies, or credentials.
            if ($e instanceof InvalidArgumentException || $e instanceof RuntimeException)
                $this->log->error($e->getMessage());
            else
                $this->log->error('Microsoft domain lookup could not complete ('.$e::class.').');
            return 1;
        }
    }

    /**
     * Canonicalize a customer DNS name before placing it in a fixed Microsoft URL path.
     *
     * @param string $domain Explicit CLI domain or comparison-map key.
     * @return string Lowercase ASCII domain; international names must use their punycode form.
     * @throws InvalidArgumentException When input is a URL, email, IP address, or invalid hostname.
     */
    private function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        if (!str_contains($domain, '.') || str_ends_with($domain, '.')
            || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($domain, FILTER_VALIDATE_IP) !== false)
            throw new InvalidArgumentException('Use an ASCII customer domain, without a URL, email address, or trailing dot.');
        return $domain;
    }

}
