<?php

declare(strict_types=1);

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Infocyph\Runwire\RuntimeCapabilities;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\TalkingBytes\Core\Result\CommunicationResult;
use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Http\Concurrent\ConcurrencyLimit;
use Infocyph\TalkingBytes\Http\Concurrent\CurlMultiTransport;
use Infocyph\TalkingBytes\Http\Concurrent\PoolResult;
use Infocyph\TalkingBytes\Http\HttpClient;
use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\Transport\CurlTransport;

require_once __DIR__ . '/Fixtures/filesystem.php';


final class ConcurrentHttpTestServer
{
    /**
     * @param array<int, resource|null> $pipes
     */
    private function __construct(
        private mixed $process,
        private array $pipes,
        private string $workDir,
        public int $port,
    ) {}

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * @param array<string, int> $delays
     *
     * @throws \RuntimeException
     */
    public static function start(array $delays): self
    {
        $workDir = sys_get_temp_dir() . '/talkingbytes-http-multi-' . bin2hex(random_bytes(6));
        mkdir($workDir, 0775, true);

        $scenarioPath = $workDir . '/scenario.json';
        $readyPath = $workDir . '/ready.json';
        file_put_contents($scenarioPath, json_encode($delays, JSON_THROW_ON_ERROR));

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/concurrent-http-server.php'],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $workDir,
        );

        if (!is_resource($process)) {
            self::cleanupDirectory($workDir);

            throw new RuntimeException('Unable to start concurrent HTTP test server.');
        }

        if (is_resource($pipes[0] ?? null)) {
            fclose($pipes[0]);
            $pipes[0] = null;
        }

        $port = self::waitForReadyPort($process, $pipes, $readyPath);

        return new self($process, $pipes, $workDir, $port);
    }

    /**
     * @return array<string, int>
     */
    public function requestTimes(): array
    {
        $reportPath = $this->workDir . '/report.json';
        $deadline = microtime(true) + 1.0;

        while (!is_file($reportPath) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        $decoded = is_file($reportPath)
            ? json_decode((string) file_get_contents($reportPath), true)
            : null;
        $times = is_array($decoded) ? ($decoded['request_times'] ?? []) : [];

        if (!is_array($times)) {
            return [];
        }

        $normalized = [];
        foreach ($times as $path => $milliseconds) {
            if (is_string($path) && is_int($milliseconds)) {
                $normalized[$path] = $milliseconds;
            }
        }

        return $normalized;
    }

    public function stop(): void
    {
        foreach ([1, 2] as $index) {
            $pipe = $this->pipes[$index] ?? null;
            $this->pipes[$index] = null;
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                proc_terminate($this->process);
            }

            proc_close($this->process);
            $this->process = null;
        }

        self::cleanupDirectory($this->workDir);
    }

    private static function cleanupDirectory(string $directory): void
    {
        foreach (talkingBytesFixtureGlob($directory . '/*') as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        if (is_dir($directory)) {
            rmdir($directory);
        }
    }

    /**
     * @param resource $process
     * @param array<int, resource|null> $pipes
     *
     * @throws \RuntimeException
     */
    private static function waitForReadyPort(mixed $process, array $pipes, string $readyPath): int
    {
        $deadline = microtime(true) + 2.0;

        while (microtime(true) < $deadline) {
            $decoded = is_file($readyPath) ? talkingBytesFixtureJsonArray(json_decode((string) file_get_contents($readyPath), true)) : null;
            $port = talkingBytesFixturePort($decoded['port'] ?? null);
            if ($port !== null) {
                return $port;
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }

            usleep(10_000);
        }

        $errorPipe = $pipes[2] ?? null;
        $stderr = is_resource($errorPipe) ? stream_get_contents($errorPipe) : '';

        throw new RuntimeException('Concurrent HTTP test server did not start: ' . (string) $stderr);
    }
}

it('preserves request keys in concurrent pool results', function (): void {
    $requests = [
        'users' => HttpRequest::get('https://example.com/users')->blockHosts(['example.com']),
        'orders' => HttpRequest::get('https://example.com/orders')->blockHosts(['example.com']),
    ];

    $pool = (new CurlMultiTransport())->sendMany($requests, maxConcurrency: 10, stopOnFailure: false);

    expect(array_keys($pool->all()))->toBe(['users', 'orders']);
    expect($pool->get('users'))->toBeInstanceOf(CommunicationResult::class);
    expect($pool->get('orders'))->toBeInstanceOf(CommunicationResult::class);
});

it('supports pool result helper methods', function (): void {
    $pool = new PoolResult([
        'ok' => CommunicationResult::success(statusCode: 200),
        'bad' => CommunicationResult::failure('boom', statusCode: 500),
    ]);

    expect($pool->successfulCount())->toBe(1);
    expect($pool->failedCount())->toBe(1);
    expect(array_keys($pool->successful()))->toBe(['ok']);
    expect(array_keys($pool->failed()))->toBe(['bad']);
    expect($pool->firstError()?->error)->toBe('boom');
    expect($pool->get('missing'))->toBeNull();
});

it('counts pool results without changing filtered key order', function (): void {
    $ok = CommunicationResult::success(statusCode: 200);
    $bad = CommunicationResult::failure('boom', statusCode: 500);
    foreach ([[], [7 => $ok], ['bad' => $bad], [7 => $ok, 'bad' => $bad, 2 => $ok]] as $results) {
        $pool = new PoolResult($results);
        expect($pool->successfulCount())->toBe(count($pool->successful()))
            ->and($pool->failedCount())->toBe(count($pool->failed()))
            ->and($pool->successfulCount() + $pool->failedCount())->toBe(count($results))
            ->and($pool->all())->toBe($results);
    }
});

it('stops scheduling new work after a failure when enabled', function (): void {
    $poolClient = HttpClient::multi(maxConcurrency: 1)->stopSchedulingOnFailure();
    $requests = [
        'first' => HttpRequest::get('https://example.com/first')->blockHosts(['example.com']),
        'second' => HttpRequest::get('https://example.com/second')->blockHosts(['example.com']),
        'third' => HttpRequest::get('https://example.com/third')->blockHosts(['example.com']),
    ];

    $result = $poolClient->sendMany($requests);

    expect(array_keys($result->all()))->toBe(['first']);
    expect($result->metadata['stopped_scheduling'] ?? null)->toBeTrue();
});

it('uses the same request configuration path in single and multi transports', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'tb-upload-');
    expect($path)->toBeString();
    file_put_contents($path, 'payload');

    $request = HttpRequest::post('https://example.com/upload')
        ->uploadFromFile($path)
        ->raw('body');

    $singleResult = (new CurlTransport())->send($request);
    $multiResult = (new CurlMultiTransport())->sendMany(['x' => $request])->get('x');

    if (is_file($path)) {
        unlink($path);
    }

    expect($singleResult->successful)->toBeFalse();
    \PHPUnit\Framework\Assert::assertInstanceOf(CommunicationResult::class, $multiResult);
    expect($multiResult->successful)->toBeFalse();
    expect($singleResult->error)->toContain('cannot combine uploadFromFile/uploadFromStream');
    expect($multiResult->error)->toContain('cannot combine uploadFromFile/uploadFromStream');
});


it('stops admitting new requests immediately after a preparation failure', function (): void {
    $pool = HttpClient::multi(maxConcurrency: 3)->stopSchedulingOnFailure();

    $result = $pool->sendMany([
        'first' => HttpRequest::get('https://example.com/first')->blockHosts(['example.com']),
        'second' => HttpRequest::get('https://example.com/second')->blockHosts(['example.com']),
        'third' => HttpRequest::get('https://example.com/third')->blockHosts(['example.com']),
    ]);

    expect(array_keys($result->all()))->toBe(['first']);
    expect($result->metadata['stopped_scheduling'] ?? null)->toBeTrue();
    expect($result->metadata['cancelled'] ?? null)->toBeFalse();
});

it('returns deterministic cancelled results before pool scheduling starts', function (): void {
    $pool = HttpClient::multi(maxConcurrency: 2)
        ->withCancellation(CancellationSignal::fromCallable(static fn(): bool => true));

    $result = $pool->sendMany([
        'first' => HttpRequest::get('https://example.com/first'),
        'second' => HttpRequest::get('https://example.com/second'),
        'third' => HttpRequest::get('https://example.com/third'),
    ]);

    expect(array_keys($result->all()))->toBe(['first', 'second', 'third']);
    expect($result->metadata['stopped_scheduling'] ?? null)->toBeTrue();
    expect($result->metadata['cancelled'] ?? null)->toBeTrue();

    foreach ($result->all() as $cancelled) {
        expect($cancelled->successful)->toBeFalse();
        expect($cancelled->metadata['cancelled'] ?? null)->toBeTrue();
        expect($cancelled->metadata['started'] ?? null)->toBeFalse();
    }
});


it('refills the rolling window as soon as a fast request completes', function (): void {
    $server = ConcurrentHttpTestServer::start([
        '/slow' => 700,
        '/fast-one' => 100,
        '/fast-two' => 10,
    ]);

    try {
        $baseUrl = sprintf('http://127.0.0.1:%d', $server->port);
        $result = HttpClient::multi(maxConcurrency: 2)->sendMany([
            'slow' => HttpRequest::get($baseUrl . '/slow'),
            'fast-one' => HttpRequest::get($baseUrl . '/fast-one'),
            'fast-two' => HttpRequest::get($baseUrl . '/fast-two'),
        ]);

        expect($result->successfulCount())->toBe(3);
        expect(array_keys($result->all()))->toBe(['slow', 'fast-one', 'fast-two']);

        $times = $server->requestTimes();
        expect($times)->toHaveKeys(['/slow', '/fast-one', '/fast-two']);
        expect($times['/fast-two'] - $times['/slow'])->toBeLessThan(350);
    } finally {
        $server->stop();
    }
});

it('cancels active curl handles cooperatively', function (): void {
    $server = ConcurrentHttpTestServer::start(['/slow' => 1000]);

    try {
        $baseUrl = sprintf('http://127.0.0.1:%d', $server->port);
        $startedAt = microtime(true);
        $cancellation = CancellationSignal::fromCallable(
            static fn(): bool => (microtime(true) - $startedAt) >= 0.1,
        );

        $result = HttpClient::multi(maxConcurrency: 1, cancellation: $cancellation)->sendMany([
            'slow' => HttpRequest::get($baseUrl . '/slow'),
        ]);

        $cancelled = $result->get('slow');
        \PHPUnit\Framework\Assert::assertInstanceOf(CommunicationResult::class, $cancelled);
        expect($cancelled->successful)->toBeFalse();
        expect($cancelled->metadata['cancelled'] ?? null)->toBeTrue();
        expect($cancelled->metadata['started'] ?? null)->toBeTrue();
        expect($result->metadata['cancelled'] ?? null)->toBeTrue();
    } finally {
        $server->stop();
    }
});


/** @throws \InvalidArgumentException */
function concurrentHttpRunwireContext(): RuntimeContext
{
    return RuntimeContext::fromCapabilities(
        new RuntimeCapabilities(
            driver: RuntimeDriver::NATIVE,
            persistentProcess: true,
            persistentApplication: true,
            ownsEventLoop: true,
            runwireLoopAvailable: true,
            supportsAsyncIo: true,
            supportsRunwireCoroutines: true,
        ),
        mode: 'native',
        concurrent: true,
    );
}

it('lets Runwire peers progress while the concurrent curl driver waits', function (): void {
    $server = ConcurrentHttpTestServer::start(['/slow' => 150]);
    $runtime = concurrentHttpRunwireContext();
    $events = [];

    try {
        $result = (new CoroutineRuntime())->run(
            static function (CoroutineScope $scope) use ($runtime, $server, &$events): PoolResult {
                $scope->spawn(static function () use ($scope, &$events): void {
                    $scope->sleep(0.02);
                    $events[] = 'peer';
                });

                $pool = HttpClient::multi(maxConcurrency: 1)
                    ->withRunwire($runtime, scope: $scope);

                $result = $pool->sendMany([
                    'slow' => HttpRequest::get(sprintf('http://127.0.0.1:%d/slow', $server->port)),
                ]);
                $events[] = 'pool';

                return $result;
            },
        );

        expect($result->successfulCount())->toBe(1)
            ->and($events)->toBe(['peer', 'pool']);
    } finally {
        $server->stop();
    }
});

it('stops a concurrent pool at the bound Runwire request deadline', function (): void {
    $server = ConcurrentHttpTestServer::start(['/slow' => 500]);
    $runtime = concurrentHttpRunwireContext();
    $request = RequestContext::create(
        $runtime,
        new RequestExecutionPolicy(maxExecutionSeconds: 0.05),
    );

    try {
        $startedAt = microtime(true);
        $result = HttpClient::multi(maxConcurrency: 1)
            ->withRunwire($runtime, $request)
            ->sendMany([
                'slow' => HttpRequest::get(sprintf('http://127.0.0.1:%d/slow', $server->port)),
            ]);
        $elapsed = microtime(true) - $startedAt;

        $slow = $result->get('slow');
        \PHPUnit\Framework\Assert::assertInstanceOf(CommunicationResult::class, $slow);
        expect($slow->successful)->toBeFalse()
            ->and($slow->metadata['deadline_exceeded'] ?? false)->toBeTrue()
            ->and($result->metadata['deadline_exceeded'] ?? false)->toBeTrue()
            ->and($elapsed)->toBeLessThan(0.4);
    } finally {
        $request->complete();
        $server->stop();
    }
});

it('enforces the same concurrency invariant for scalar pool admission and public limit values', function (): void {
    foreach ([0, -1] as $invalid) {
        expect(fn() => new ConcurrencyLimit($invalid))
            ->toThrow(InvalidArgumentException::class, 'Concurrency limit must be at least 1.');
        expect(fn() => (new CurlMultiTransport())->sendMany([], $invalid))
            ->toThrow(InvalidArgumentException::class, 'Concurrency limit must be at least 1.');
    }

    expect((new ConcurrencyLimit(1))->value)->toBe(1);
    expect((new CurlMultiTransport())->sendMany([], 1)->all())->toBe([]);
});
