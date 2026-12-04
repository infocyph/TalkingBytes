<?php

declare(strict_types=1);

use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeCapabilities;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\TalkingBytes\Http\Concurrent\RequestPool;
use Infocyph\TalkingBytes\Http\HttpClient;
use Infocyph\TalkingBytes\Http\HttpRequest;

/**
 * @phpstan-type WindowResult array{
 *     requests:int,
 *     errors:int,
 *     timeouts:int,
 *     batch_latency_ms:list<float>,
 *     max_resource_count:int
 * }
 * @phpstan-type TrialResult array{
 *     requests:int,
 *     errors:int,
 *     timeouts:int,
 *     batch_latency_ms:list<float>,
 *     max_resource_count:int,
 *     warmup_requests:int,
 *     warmup_errors:int,
 *     warmup_timeouts:int,
 *     elapsed_seconds:float,
 *     rpm:float,
 *     cpu_percent:float,
 *     memory_bytes:int,
 *     resource_delta:int
 * }
 * @phpstan-type LevelResult array{
 *     concurrency:int,
 *     batch_size:int,
 *     median_rpm:float,
 *     p50_batch_latency_ms:float,
 *     p95_batch_latency_ms:float,
 *     p99_batch_latency_ms:float,
 *     requests:int,
 *     errors:int,
 *     timeouts:int,
 *     warmup_requests:int,
 *     warmup_errors:int,
 *     warmup_timeouts:int,
 *     max_cpu_percent:float,
 *     max_memory_bytes:int,
 *     max_resource_count:int,
 *     max_resource_delta:int,
 *     trial_results:list<TrialResult>
 * }
 * @phpstan-type PerformanceReport array{
 *     revision:string,
 *     mode:string,
 *     trials:int,
 *     warmup_seconds:float,
 *     steady_state_seconds:float,
 *     server_delay_us:int,
 *     levels:list<LevelResult>
 * }
 */
final readonly class SustainedHttpPerformance
{
    private const int BATCH_MULTIPLIER = 2;

    /** @var list<int> */
    private const array CONCURRENCY_LEVELS = [5, 20, 50];

    private const int DELAY_MICROSECONDS = 10_000;

    private const float STEADY_STATE_SECONDS = 5.0;

    private const int TRIALS = 3;

    private const float WARMUP_SECONDS = 1.0;

    public function __construct(private string $mode, private string $revision) {}

    /**
     * @return PerformanceReport
     *
     * @throws \RuntimeException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \LogicException
     *
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     *
     * @throws \OverflowException
     *
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException
     *
     * @throws \Throwable
     */
    public function run(): array
    {
        /** @var list<LevelResult> $levels */
        $levels = [];
        foreach (self::CONCURRENCY_LEVELS as $concurrency) {
            $levels[] = $this->runConcurrency($concurrency);
        }

        return [
            'revision' => $this->revision,
            'mode' => $this->mode,
            'trials' => self::TRIALS,
            'warmup_seconds' => self::WARMUP_SECONDS,
            'steady_state_seconds' => self::STEADY_STATE_SECONDS,
            'server_delay_us' => self::DELAY_MICROSECONDS,
            'levels' => $levels,
        ];
    }

    /**
     * @param array<array-key, mixed>|false $usage
     *
     * @throws \RuntimeException
     */
    private static function cpuSeconds(array|false $usage): float
    {
        if ($usage === false) {
            throw new RuntimeException('Unable to read process resource usage.');
        }

        $userSeconds = self::usageInt($usage, 'ru_utime.tv_sec');
        $systemSeconds = self::usageInt($usage, 'ru_stime.tv_sec');
        $userMicroseconds = self::usageInt($usage, 'ru_utime.tv_usec');
        $systemMicroseconds = self::usageInt($usage, 'ru_stime.tv_usec');

        return (float) ($userSeconds + $systemSeconds)
            + ((float) ($userMicroseconds + $systemMicroseconds) / 1_000_000.0);
    }

    /**
     * @param list<float|int> $values
     */
    private static function percentile(array $values, int $percentile): float
    {
        if ($values === []) {
            return 0.0;
        }

        sort($values, SORT_NUMERIC);
        $index = (int) ceil(((float) $percentile / 100.0) * (float) count($values)) - 1;

        return (float) $values[max(0, min(count($values) - 1, $index))];
    }

    /**
     * @param array<array-key, mixed> $usage
     *
     * @throws \RuntimeException
     */
    private static function usageInt(array $usage, string $key): int
    {
        $value = $usage[$key] ?? 0;
        if (!is_int($value)) {
            throw new RuntimeException(sprintf('Invalid process resource field: %s.', $key));
        }

        return $value;
    }

    /**
     * @return TrialResult
     *
     * @throws \RuntimeException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function executePoolTrial(RequestPool $pool, int $port, int $concurrency): array
    {
        $warmup = $this->executeWindow($pool, $port, $concurrency, self::WARMUP_SECONDS, false);

        $resourcesBefore = count(get_resources());
        $usageBefore = getrusage();

        $startedAt = hrtime(true);
        $steady = $this->executeWindow($pool, $port, $concurrency, self::STEADY_STATE_SECONDS, true);
        $elapsedSeconds = (float) (hrtime(true) - $startedAt) / 1_000_000_000.0;

        $usageAfter = getrusage();

        $resourcesAfter = count(get_resources());
        $cpuSeconds = self::cpuSeconds($usageAfter) - self::cpuSeconds($usageBefore);
        $successfulRequests = max(0, $steady['requests'] - $steady['errors']);

        return [
            ...$steady,
            'warmup_requests' => $warmup['requests'],
            'warmup_errors' => $warmup['errors'],
            'warmup_timeouts' => $warmup['timeouts'],
            'elapsed_seconds' => $elapsedSeconds,
            'rpm' => $elapsedSeconds > 0.0
                ? (float) $successfulRequests / $elapsedSeconds * 60.0
                : 0.0,
            'cpu_percent' => $elapsedSeconds > 0.0
                ? ($cpuSeconds / $elapsedSeconds) * 100.0
                : 0.0,
            'memory_bytes' => memory_get_peak_usage(true),
            'resource_delta' => $resourcesAfter - $resourcesBefore,
        ];
    }

    /**
     * @return TrialResult
     *
     * @throws \InvalidArgumentException
     *
     * @throws \LogicException
     *
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     *
     * @throws \OverflowException
     *
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException
     *
     * @throws \RuntimeException
     *
     * @throws \Throwable
     */
    private function executeTrial(int $port, int $concurrency): array
    {
        if ($this->mode === 'unbound') {
            return $this->executePoolTrial(
                HttpClient::multi($concurrency),
                $port,
                $concurrency,
            );
        }
        if ($this->mode !== 'runwire') {
            throw new InvalidArgumentException('Unsupported sustained HTTP performance mode.');
        }

        $runtime = RuntimeContext::fromCapabilities(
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

        return new CoroutineRuntime()->run(
            fn(CoroutineScope $scope): array => $this->executePoolTrial(
                HttpClient::multi($concurrency)->withRunwire($runtime, scope: $scope),
                $port,
                $concurrency,
            ),
        );
    }

    /**
     * @return WindowResult
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function executeWindow(
        RequestPool $pool,
        int $port,
        int $concurrency,
        float $durationSeconds,
        bool $recordLatency,
    ): array {
        /** @var list<float> $latencies */
        $latencies = [];
        $errors = 0;
        $timeouts = 0;
        $requestsCompleted = 0;
        $requestNumber = 0;
        $maxResourceCount = count(get_resources());
        $batchSize = max(1, $concurrency * self::BATCH_MULTIPLIER);
        $deadline = hrtime(true) + (int) round($durationSeconds * 1_000_000_000.0);

        do {
            $requests = [];
            for ($offset = 0; $offset < $batchSize; $offset++) {
                $requestNumber++;
                $requests[$requestNumber] = HttpRequest::get(sprintf(
                    'http://127.0.0.1:%d/bench/%d',
                    $port,
                    $requestNumber,
                ));
            }

            $startedAt = hrtime(true);
            $result = $pool->sendMany($requests);
            if ($recordLatency) {
                $latencies[] = (hrtime(true) - $startedAt) / 1_000_000;
            }

            $requestsCompleted += count($requests);
            $errors += $result->failedCount();
            $maxResourceCount = max($maxResourceCount, count(get_resources()));

            foreach ($result->failed() as $failure) {
                $error = strtolower((string) $failure->error);
                if (
                    str_contains($error, 'timeout')
                    || ($failure->metadata['deadline_exceeded'] ?? false) === true
                ) {
                    $timeouts++;
                }
            }
        } while (hrtime(true) < $deadline);

        return [
            'requests' => $requestsCompleted,
            'errors' => $errors,
            'timeouts' => $timeouts,
            'batch_latency_ms' => $latencies,
            'max_resource_count' => $maxResourceCount,
        ];
    }

    /**
     * @return LevelResult
     *
     * @throws \RuntimeException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \LogicException
     *
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     *
     * @throws \OverflowException
     *
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException
     *
     * @throws \Throwable
     */
    private function runConcurrency(int $concurrency): array
    {
        /** @var list<TrialResult> $trials */
        $trials = [];
        /** @var list<float> $batchLatencies */
        $batchLatencies = [];

        for ($trial = 0; $trial < self::TRIALS; $trial++) {
            $result = $this->runTrial($concurrency);
            $trials[] = $result;
            array_push($batchLatencies, ...$result['batch_latency_ms']);
        }

        /** @var list<float> $rpms */
        $rpms = array_column($trials, 'rpm');
        $cpuPercents = array_column($trials, 'cpu_percent');
        $memoryValues = array_column($trials, 'memory_bytes');
        $resourceCounts = array_column($trials, 'max_resource_count');
        $resourceDeltas = array_column($trials, 'resource_delta');

        return [
            'concurrency' => $concurrency,
            'batch_size' => $concurrency * self::BATCH_MULTIPLIER,
            'median_rpm' => self::percentile($rpms, 50),
            'p50_batch_latency_ms' => self::percentile($batchLatencies, 50),
            'p95_batch_latency_ms' => self::percentile($batchLatencies, 95),
            'p99_batch_latency_ms' => self::percentile($batchLatencies, 99),
            'requests' => array_sum(array_column($trials, 'requests')),
            'errors' => array_sum(array_column($trials, 'errors')),
            'timeouts' => array_sum(array_column($trials, 'timeouts')),
            'warmup_requests' => array_sum(array_column($trials, 'warmup_requests')),
            'warmup_errors' => array_sum(array_column($trials, 'warmup_errors')),
            'warmup_timeouts' => array_sum(array_column($trials, 'warmup_timeouts')),
            'max_cpu_percent' => max($cpuPercents),
            'max_memory_bytes' => max($memoryValues),
            'max_resource_count' => max($resourceCounts),
            'max_resource_delta' => max($resourceDeltas),
            'trial_results' => $trials,
        ];
    }

    /**
     * @return TrialResult
     *
     * @throws \RuntimeException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \LogicException
     *
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineOverflowException
     *
     * @throws \OverflowException
     *
     * @throws \Infocyph\Runwire\Coroutine\Exception\CoroutineDeadlockException
     *
     * @throws \Throwable
     */
    private function runTrial(int $concurrency): array
    {
        [$process, $pipes, $port, $readyPath] = $this->startServer();

        try {
            return $this->executeTrial($port, $concurrency);
        } finally {
            $this->stopServer($process, $pipes, $readyPath);
        }
    }

    /**
     * @return array{0:resource,1:array<int, resource>,2:int,3:string}
     *
     * @throws \RuntimeException
     */
    private function startServer(): array
    {
        $directory = sys_get_temp_dir() . '/tb-throughput-' . bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Unable to create sustained HTTP server directory.');
        }
        $readyPath = $directory . '/ready.json';

        $process = proc_open(
            [
                PHP_BINARY,
                __DIR__ . '/server.php',
                '0',
                (string) self::DELAY_MICROSECONDS,
            ],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $directory,
        );
        if (!is_resource($process)) {
            rmdir($directory);

            throw new RuntimeException('Unable to start sustained HTTP performance server.');
        }

        if (is_resource($pipes[0] ?? null)) {
            fclose($pipes[0]);
            unset($pipes[0]);
        }

        $port = $this->waitForReadyPort($process, $readyPath);
        if ($port < 1) {
            $error = '';
            if (isset($pipes[2])) {
                stream_set_blocking($pipes[2], false);
                $error = trim((string) stream_get_contents($pipes[2]));
            }
            $this->stopServer($process, $pipes, $readyPath);

            throw new RuntimeException('Sustained HTTP performance server did not become ready.'
                . ($error === '' ? '' : ' ' . $error));
        }

        /** @var array<int, resource> $pipes */
        return [$process, $pipes, $port, $readyPath];
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function stopServer(mixed $process, array $pipes, string $readyPath): void
    {
        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process);
        }

        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        proc_close($process);

        foreach ([$readyPath, $readyPath . '.tmp'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir(dirname($readyPath));
    }

    /** @param resource $process */
    private function waitForReadyPort(mixed $process, string $readyPath): int
    {
        $deadline = hrtime(true) + 3_000_000_000;
        while (hrtime(true) < $deadline) {
            $status = proc_get_status($process);
            $ready = is_file($readyPath) ? json_decode((string) file_get_contents($readyPath), true) : null;
            $port = is_array($ready) ? ($ready['port'] ?? null) : null;
            if (is_int($port) && $port > 0 && $port <= 65535) {
                return $port;
            }
            if (!$status['running']) {
                break;
            }
            usleep(10_000);
        }

        return 0;
    }
}

$outputPath = match ($argv[1] ?? '') {
    'baseline' => __DIR__ . '/../../build/sustained-performance/baseline.json',
    'candidate-unbound' => __DIR__ . '/../../build/sustained-performance/candidate-unbound.json',
    'candidate-runwire' => __DIR__ . '/../../build/sustained-performance/candidate-runwire.json',
    'baseline-confirm' => __DIR__ . '/../../build/sustained-performance/baseline-confirm.json',
    'candidate-unbound-confirm' => __DIR__ . '/../../build/sustained-performance/candidate-unbound-confirm.json',
    'candidate-runwire-confirm' => __DIR__ . '/../../build/sustained-performance/candidate-runwire-confirm.json',
    default => throw new InvalidArgumentException('Unknown sustained HTTP report.'),
};
$mode = match ($argv[2] ?? '') {
    'unbound' => 'unbound',
    'runwire' => 'runwire',
    default => throw new InvalidArgumentException('Unknown sustained HTTP mode.'),
};
$revision = $argv[3] ?? '';
if (preg_match('/^[0-9a-f]{40}$/D', $revision) !== 1) {
    throw new InvalidArgumentException('Expected a full compared Git revision.');
}

$report = new SustainedHttpPerformance($mode, $revision)->run();
file_put_contents(
    $outputPath,
    json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL,
);

foreach ($report['levels'] as $level) {
    printf(
        "%s %s c=%d: %.2f RPM, p95 %.2f ms, errors %d, timeouts %d\n",
        htmlspecialchars($revision, ENT_QUOTES, 'UTF-8'),
        $mode,
        $level['concurrency'],
        $level['median_rpm'],
        $level['p95_batch_latency_ms'],
        $level['errors'],
        $level['timeouts'],
    );
}
