<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use rizwanjiwan\common\classes\MicrosoftDomainLookupCommand;
use rizwanjiwan\common\classes\MicrosoftOpenIdProvider;

require_once dirname(__DIR__).'/vendor/autoload.php';

/** Fictional directory IDs for mocked HTTP responses; never use customer identifiers here. */
const DOMAIN_LOOKUP_TENANT = '22222222-3333-4444-5555-666666666666';
const DOMAIN_LOOKUP_OTHER_TENANT = '11111111-2222-3333-4444-555555555555';

/** Keeps an actual command, its mock HTTP queue, and separate output/log streams together. */
final class DomainLookupFixture
{
    public readonly MicrosoftDomainLookupCommand $command;
    public readonly MockHandler $http;
    public readonly TestHandler $logs;
    /** @var resource JSON output stream owned by this fixture. */
    private mixed $output;

    /**
     * @param array<Response|Throwable> $responses HTTP results consumed by the real Guzzle client.
     * @throws RuntimeException When a test output stream cannot be created.
     */
    public function __construct(array $responses = [])
    {
        $this->http = new MockHandler($responses);
        $this->logs = new TestHandler();
        $this->output = fopen('php://temp', 'w+');
        if ($this->output === false)
            throw new RuntimeException('Unable to create test output stream.');
        $this->command = new MicrosoftDomainLookupCommand(new Client(['handler' => $this->http]),
            new Logger('domain-lookup-test', [$this->logs]), $this->output);
    }

    /** @return string Actual command output, independent of diagnostic logging. */
    public function output(): string
    {
        rewind($this->output);
        return stream_get_contents($this->output);
    }

    /** @return void Release the test's stream resource. */
    public function __destruct()
    {
        fclose($this->output);
    }
}

/**
 * Fail a command-boundary assertion without requiring live credentials or network access.
 * @param bool $condition Required behavior.
 * @param string $message Explanation suitable for the regression-test output.
 * @return void
 * @throws RuntimeException When the command fails the assertion.
 */
function requireDomainLookup(bool $condition, string $message): void
{
    if (!$condition)
        throw new RuntimeException($message);
}

/**
 * Build a public discovery response using Microsoft's actual issuer/key URL shapes.
 * @param string $tenantId Directory returned by the mock domain lookup.
 * @return Response JSON HTTP response at the provider boundary.
 */
function domainLookupResponse(string $tenantId = DOMAIN_LOOKUP_TENANT): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'issuer' => 'https://login.microsoftonline.com/'.$tenantId.'/v2.0',
        'jwks_uri' => 'https://login.microsoftonline.com/'.$tenantId.'/discovery/v2.0/keys',
    ], JSON_THROW_ON_ERROR));
}

// Exercise the real command with a real HTTP client and only its network responses mocked.
$fixture = new DomainLookupFixture([domainLookupResponse(), domainLookupResponse(DOMAIN_LOOKUP_OTHER_TENANT)]);
requireDomainLookup($fixture->command->run([' EXAMPLE.ORG ', 'example.org', 'customer.example']) === 0, 'Valid domains failed.');
requireDomainLookup(json_decode($fixture->output(), true, 512, JSON_THROW_ON_ERROR)
    === ['customer.example' => DOMAIN_LOOKUP_TENANT, 'example.org' => DOMAIN_LOOKUP_OTHER_TENANT],
    'Domain map was not canonical, sorted, or deduplicated.');
$request = $fixture->http->getLastRequest();
$options = $fixture->http->getLastOptions();
requireDomainLookup((string)$request->getUri() === 'https://login.microsoftonline.com/example.org/v2.0/.well-known/openid-configuration'
    && $request->getMethod() === 'GET' && !$request->hasHeader('Authorization'), 'Lookup sent an unexpected URL or credential.');
requireDomainLookup($options['timeout'] === 10 && $options['connect_timeout'] === 3
    && $options['allow_redirects'] === false && $options['verify'] === true, 'Lookup lost its transport restrictions.');
requireDomainLookup(!str_contains($fixture->output(), 'Resolved'), 'Diagnostics contaminated JSON output.');

foreach ([[], ['http://example.org'], ['u@example.org'], ['127.0.0.1'], ['localhost'], ['example.org/other'],
    ['example.org.'], ['--unknown'], ['--compare='], ['--compare=a', '--compare=b', 'example.org'],
    [str_repeat('a', 64).'.example'], ["bad\nname.example"]] as $arguments)
{
    $fixture = new DomainLookupFixture();
    requireDomainLookup($fixture->command->run($arguments) === 1 && $fixture->http->count() === 0
        && $fixture->output() === '', 'Invalid input was accepted or produced an output map.');
}

foreach ([new Response(302, ['Location' => 'https://attacker.invalid/metadata']),
    new Response(404, [], 'private-response-body'), new Response(200, [], 'not-json'),
    new Response(200, [], '[]'),
    new Response(200, [], '{"issuer":"https://attacker.invalid/tenant/v2.0"}'),
    new Response(200, [], '{"issuer":"https://login.microsoftonline.com/{tenantid}/v2.0"}'),
    new Response(200, [], json_encode(['issuer' => 'https://login.microsoftonline.com/'.DOMAIN_LOOKUP_TENANT.'/v2.0',
        'jwks_uri' => 'https://attacker.invalid/keys'], JSON_THROW_ON_ERROR)),
    domainLookupResponse(MicrosoftOpenIdProvider::PERSONAL_TENANT_ID),
    new ConnectException('private-response-body', new Request('GET', 'https://login.microsoftonline.com/'))] as $response)
{
    $fixture = new DomainLookupFixture([$response]);
    requireDomainLookup($fixture->command->run(['example.org']) === 1 && $fixture->output() === '',
        'Invalid or personal-account metadata produced a customer trust map.');
    requireDomainLookup(!str_contains(json_encode($fixture->logs->getRecords(), JSON_THROW_ON_ERROR), 'private-response-body'),
        'Command logged a provider response body.');
}

$fixture = new DomainLookupFixture([domainLookupResponse(), new Response(503)]);
requireDomainLookup($fixture->command->run(['first.example', 'second.example']) === 1 && $fixture->output() === '',
    'A partial domain result was emitted as a complete map.');

$baselinePath = tempnam(sys_get_temp_dir(), 'commonpub-domain-map-');
requireDomainLookup($baselinePath !== false, 'Unable to create comparison fixture.');
try
{
    $baseline = json_encode(['example.org' => DOMAIN_LOOKUP_TENANT], JSON_THROW_ON_ERROR);
    file_put_contents($baselinePath, $baseline);
    $fixture = new DomainLookupFixture([domainLookupResponse()]);
    requireDomainLookup($fixture->command->run(['--compare='.$baselinePath, 'example.org']) === 0,
        'Unchanged reviewed map was reported as changed.');
    requireDomainLookup(file_get_contents($baselinePath) === $baseline, 'Lookup modified the reviewed file.');

    $fixture = new DomainLookupFixture([domainLookupResponse(DOMAIN_LOOKUP_OTHER_TENANT)]);
    requireDomainLookup($fixture->command->run(['example.org', '--compare='.$baselinePath]) === 2
        && json_decode($fixture->output(), true, 512, JSON_THROW_ON_ERROR)['example.org'] === DOMAIN_LOOKUP_OTHER_TENANT,
        'A changed tenant was not returned for review with exit code 2.');
    requireDomainLookup(file_get_contents($baselinePath) === $baseline, 'Changed mapping replaced reviewed trust.');
    requireDomainLookup($fixture->logs->hasWarningRecords(), 'Changed mapping did not produce a warning.');

    $fixture = new DomainLookupFixture([domainLookupResponse(DOMAIN_LOOKUP_OTHER_TENANT)]);
    requireDomainLookup($fixture->command->run(['--compare='.$baselinePath, 'new.example']) === 2,
        'Added and removed domains did not produce a review result.');

    foreach (['[]', 'null', '{invalid}', '{"example.org":"not-a-guid"}',
        '{"example.org":"'.DOMAIN_LOOKUP_TENANT.'","EXAMPLE.ORG":"'.DOMAIN_LOOKUP_OTHER_TENANT.'"}'] as $invalidBaseline)
    {
        file_put_contents($baselinePath, $invalidBaseline);
        $fixture = new DomainLookupFixture([domainLookupResponse()]);
        requireDomainLookup($fixture->command->run(['--compare='.$baselinePath, 'example.org']) === 1
            && $fixture->http->count() === 1 && $fixture->output() === '', 'Invalid baseline was silently accepted.');
    }
}
finally
{
    unlink($baselinePath);
}

// Verify the actual executable's argument and stream wiring without making HTTP requests.
foreach (['--help', 'not-an-email@example.com'] as $argument)
{
    $process = proc_open([PHP_BINARY, dirname(__DIR__).'/scripts/resolve-microsoft-domains.php', $argument],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    requireDomainLookup(is_resource($process), 'Unable to start the CLI integration check.');
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($argument === '--help')
        requireDomainLookup($status === 0 && str_starts_with($stdout, 'Usage:') && $stderr === '', 'CLI help failed.');
    else
        requireDomainLookup($status === 1 && $stdout === '' && str_contains($stderr, 'ASCII customer domain'), 'CLI errors did not go to stderr.');
}

echo "Microsoft domain lookup checks passed.\n";
