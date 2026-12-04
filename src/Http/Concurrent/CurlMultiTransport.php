<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Http\Concurrent;

use Infocyph\TalkingBytes\Core\Event\BestEffortEventDispatcher;
use Infocyph\TalkingBytes\Core\Event\EventDispatcher;
use Infocyph\TalkingBytes\Core\Event\NullEventDispatcher;
use Infocyph\TalkingBytes\Core\Result\CommunicationResult;
use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Core\Support\Clock;
use Infocyph\TalkingBytes\Core\Support\ObservabilitySanitizer;
use Infocyph\TalkingBytes\Core\Support\OperationDeadline;
use Infocyph\TalkingBytes\Core\Support\Sleeper;
use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\Internal\CurlHandleConfigurator;
use Infocyph\TalkingBytes\Http\Internal\CurlResultFactory;
use Infocyph\TalkingBytes\Http\Internal\RequestSecurityGuard;
use Infocyph\TalkingBytes\Http\Internal\ResponseBodyCollector;
use Infocyph\TalkingBytes\Http\Internal\ResponseHeaderCollector;
use Infocyph\TalkingBytes\Http\Internal\UploadHandleManager;
use Infocyph\TalkingBytes\Http\Support\HttpRedactor;
use InvalidArgumentException;

final readonly class CurlMultiTransport
{
    private Clock $clock;

    private EventDispatcher $events;

    private Sleeper $sleeper;

    public function __construct(
        ?Sleeper $sleeper = null,
        ?EventDispatcher $events = null,
        ?Clock $clock = null,
        private bool $cooperativeWait = false,
    ) {
        $this->sleeper = $sleeper ?? Sleeper::system();
        $this->events = new BestEffortEventDispatcher($events ?? new NullEventDispatcher());
        $this->clock = $clock ?? Clock::system();
    }

    /**
     * @param array<int|string, HttpRequest> $requests
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    public function sendMany(
        array $requests,
        int $maxConcurrency = 10,
        bool $stopOnFailure = false,
        ?CancellationSignal $cancellation = null,
        ?OperationDeadline $operationDeadline = null,
    ): PoolResult {
        $this->events->dispatch('http.pool.start', [
            'request_count' => count($requests),
            'max_concurrency' => $maxConcurrency,
            'stop_on_failure' => $stopOnFailure,
            'transport' => 'curl-multi',
        ]);

        $limit = new ConcurrencyLimit($maxConcurrency);
        $startedAt = $this->clock->monotonic();
        $keys = array_keys($requests);

        /** @var array<int|string, CommunicationResult> $results */
        $results = [];

        if ($keys === []) {
            return $this->finishPool($requests, $results, $startedAt, false, false, false);
        }

        $multiHandle = curl_multi_init();
        $configurator = new CurlHandleConfigurator();

        /**
         * @var array<int, array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector}> $contexts
         */
        $contexts = [];

        $nextIndex = 0;
        $stoppedScheduling = false;
        $cancelled = false;
        $deadlineExceeded = false;
        $continue = true;

        try {
            while ($continue) {
                if ($operationDeadline?->expired() === true) {
                    $deadlineExceeded = true;
                    $stoppedScheduling = true;
                    $this->expireOutstanding($multiHandle, $keys, $nextIndex, $contexts, $results);

                    break;
                }
                $scheduled = $this->scheduleAvailable(
                    $multiHandle,
                    $configurator,
                    $requests,
                    $keys,
                    $nextIndex,
                    $limit->value,
                    $results,
                    $contexts,
                    $stopOnFailure,
                    $cancellation,
                    $stoppedScheduling,
                );
                $nextIndex = $scheduled['next_index'];
                $stoppedScheduling = $stoppedScheduling || $scheduled['stopped'];

                if ($scheduled['cancelled']) {
                    $cancelled = true;
                    $stoppedScheduling = true;
                    $this->cancelOutstanding($multiHandle, $keys, $nextIndex, $contexts, $results);

                    break;
                }

                if ($contexts === []) {
                    break;
                }

                $progress = $this->completeActiveCycle(
                    $multiHandle,
                    $keys,
                    $nextIndex,
                    $contexts,
                    $results,
                    $stopOnFailure,
                    $cancellation,
                    $operationDeadline,
                );
                $stoppedScheduling = $stoppedScheduling || $progress['stopped'];
                $cancelled = $progress['cancelled'];
                $continue = $progress['continue'];

            }
        } finally {
            foreach ($contexts as $context) {
                $this->abortContext($multiHandle, $context);
            }

            curl_multi_close($multiHandle);
        }

        return $this->finishPool(
            $requests,
            $this->orderResults($keys, $results),
            $startedAt,
            $stoppedScheduling,
            $cancelled,
            $deadlineExceeded,
        );
    }

    public function withCooperativeWait(Sleeper $sleeper): self
    {
        return new self($sleeper, $this->events, $this->clock, true);
    }

    private static function cancelledResult(bool $started): CommunicationResult
    {
        return CommunicationResult::failure(
            'HTTP concurrent operation cancelled.',
            metadata: [
                'transport' => 'curl-multi',
                'cancelled' => true,
                'started' => $started,
            ],
        );
    }

    private static function deadlineExceededResult(bool $started): CommunicationResult
    {
        return CommunicationResult::failure(
            'HTTP concurrent operation deadline exceeded.',
            metadata: [
                'transport' => 'curl-multi',
                'deadline_exceeded' => true,
                'started' => $started,
            ],
        );
    }

    private static function normalizeEffectiveUrl(mixed $url): string
    {
        return is_string($url) ? $url : '';
    }

    private static function normalizeRunningCount(mixed $running): int
    {
        return is_int($running) ? $running : 0;
    }

    /**
     * @param array<int, array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector}> $contexts
     */
    private static function shouldWaitForActivity(array $contexts, int $completed, int $running): bool
    {
        return $contexts !== [] && $completed === 0 && $running > 0;
    }

    /**
     * @param array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector} $context
     */
    private function abortContext(\CurlMultiHandle $multiHandle, array $context): void
    {
        $context['bodyCollector']->abort();
        UploadHandleManager::cleanup($context['request']);
        curl_multi_remove_handle($multiHandle, $context['handle']);
    }

    /**
     * @param list<int|string> $keys
     * @param array<int, array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector}> $contexts
     * @param array<int|string, CommunicationResult> $results
     */
    private function cancelOutstanding(
        \CurlMultiHandle $multiHandle,
        array $keys,
        int $nextIndex,
        array &$contexts,
        array &$results,
    ): void {
        foreach ($contexts as $handleId => $context) {
            $result = self::cancelledResult(started: true);
            $results[$context['key']] = $result;
            $this->dispatchRequestResultEvent($context['request'], $result);
            $this->abortContext($multiHandle, $context);
            unset($contexts[$handleId]);
        }

        $total = count($keys);
        for ($index = $nextIndex; $index < $total; $index++) {
            $key = $keys[$index];
            if (!array_key_exists($key, $results)) {
                $results[$key] = self::cancelledResult(started: false);
            }
        }
    }

    /**
     * @param array<int, array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector}> $contexts
     * @param array<int|string, CommunicationResult> $results
     * @return array{count:int, failure_observed:bool}
     *
     * @throws \InvalidArgumentException
     */
    private function collectCompleted(
        \CurlMultiHandle $multiHandle,
        array &$contexts,
        array &$results,
        bool $stopOnFailure,
    ): array {
        $count = 0;
        $failureObserved = false;

        while (($message = curl_multi_info_read($multiHandle)) !== false) {
            $handle = $message['handle'] ?? null;
            if (!$handle instanceof \CurlHandle) {
                continue;
            }

            $handleId = spl_object_id($handle);
            $context = $contexts[$handleId] ?? null;
            if ($context === null) {
                continue;
            }

            $result = $this->finalizeContext($context);
            $results[$context['key']] = $result;
            $this->dispatchRequestResultEvent($context['request'], $result);
            $this->releaseContext($multiHandle, $context);
            unset($contexts[$handleId]);

            $count++;
            if ($stopOnFailure && !$result->successful) {
                $failureObserved = true;
            }
        }

        return ['count' => $count, 'failure_observed' => $failureObserved];
    }

    /**
     * @return array{error:?string, running:int}
     */
    /**
     * @param list<int|string> $keys
     * @param array<int, array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector}> $contexts
     * @param array<int|string, CommunicationResult> $results
     * @return array{continue:bool,stopped:bool,cancelled:bool}
     *
     * @throws \InvalidArgumentException
     */
    private function completeActiveCycle(
        \CurlMultiHandle $multiHandle,
        array $keys,
        int $nextIndex,
        array &$contexts,
        array &$results,
        bool $stopOnFailure,
        ?CancellationSignal $cancellation,
        ?OperationDeadline $operationDeadline,
    ): array {
        $execution = $this->executeMulti($multiHandle);
        if ($execution['error'] !== null) {
            $this->failOutstanding(
                $multiHandle,
                $keys,
                $nextIndex,
                $contexts,
                $results,
                $execution['error'],
            );

            return ['continue' => false, 'stopped' => true, 'cancelled' => false];
        }

        $completed = $this->collectCompleted($multiHandle, $contexts, $results, $stopOnFailure);
        if ($cancellation?->isRequested() === true) {
            $this->cancelOutstanding($multiHandle, $keys, $nextIndex, $contexts, $results);

            return ['continue' => false, 'stopped' => true, 'cancelled' => true];
        }

        if (self::shouldWaitForActivity($contexts, $completed['count'], $execution['running'])) {
            CurlMultiActivityWaiter::wait($multiHandle, $this->sleeper, $this->cooperativeWait, $cancellation, $operationDeadline);
        }

        return ['continue' => true, 'stopped' => $completed['failure_observed'], 'cancelled' => false];
    }

    private function dispatchRequestResultEvent(HttpRequest $request, CommunicationResult $result): void
    {
        $this->events->dispatch($result->successful ? 'http.request.finish' : 'http.request.failed', [
            'method' => $request->method->value,
            'url' => HttpRedactor::redactUrl($request->buildUrl(), $request->sensitiveQueryNames()),
            'status' => $result->statusCode,
            'failure_category' => $result->successful ? null : (ObservabilitySanitizer::resultContext($result)['failure_category'] ?? 'transport_error'),
            'transport' => 'curl-multi',
        ]);
    }

    /**
     * @return array{error:?string,running:int}
     */
    private function executeMulti(\CurlMultiHandle $multiHandle): array
    {
        $running = 0;
        $status = curl_multi_exec($multiHandle, $running);
        if ($status !== CURLM_OK) {
            return [
                'error' => sprintf('cURL multi execution failed with status %d.', $status),
                'running' => 0,
            ];
        }

        return ['error' => null, 'running' => self::normalizeRunningCount($running)];
    }

    /**
     * @param list<int|string> $keys
     * @param array<int, array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector}> $contexts
     * @param array<int|string, CommunicationResult> $results
     */
    private function expireOutstanding(
        \CurlMultiHandle $multiHandle,
        array $keys,
        int $nextIndex,
        array &$contexts,
        array &$results,
    ): void {
        foreach ($contexts as $handleId => $context) {
            $result = self::deadlineExceededResult(started: true);
            $results[$context['key']] = $result;
            $this->dispatchRequestResultEvent($context['request'], $result);
            $this->abortContext($multiHandle, $context);
            unset($contexts[$handleId]);
        }

        $total = count($keys);
        for ($index = $nextIndex; $index < $total; $index++) {
            $key = $keys[$index];
            if (!array_key_exists($key, $results)) {
                $results[$key] = self::deadlineExceededResult(started: false);
            }
        }
    }

    /**
     * @param list<int|string> $keys
     * @param array<int, array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector}> $contexts
     * @param array<int|string, CommunicationResult> $results
     */
    private function failOutstanding(
        \CurlMultiHandle $multiHandle,
        array $keys,
        int $nextIndex,
        array &$contexts,
        array &$results,
        string $error,
    ): void {
        foreach ($contexts as $handleId => $context) {
            $result = CommunicationResult::failure($error, metadata: [
                'transport' => 'curl-multi',
                'scheduler_error' => true,
                'started' => true,
            ]);
            $results[$context['key']] = $result;
            $this->dispatchRequestResultEvent($context['request'], $result);
            $this->abortContext($multiHandle, $context);
            unset($contexts[$handleId]);
        }

        $total = count($keys);
        for ($index = $nextIndex; $index < $total; $index++) {
            $key = $keys[$index];
            if (!array_key_exists($key, $results)) {
                $results[$key] = CommunicationResult::failure($error, metadata: [
                    'transport' => 'curl-multi',
                    'scheduler_error' => true,
                    'started' => false,
                ]);
            }
        }
    }

    /**
     * @param array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector} $context
     *
     * @throws \InvalidArgumentException
     */
    private function finalizeContext(array $context): CommunicationResult
    {
        $rawBody = curl_multi_getcontent($context['handle']);
        $info = curl_getinfo($context['handle']);
        $streamFinalizeError = $context['bodyCollector']->finalize();
        $body = is_string($rawBody) ? $rawBody : $context['bodyCollector']->responseBody();

        if ($streamFinalizeError !== null) {
            return CommunicationResult::failure(
                $streamFinalizeError,
                metadata: ['transport' => 'curl-multi', 'curl' => is_array($info) ? $info : []],
            );
        }

        $result = CurlResultFactory::fromExecution(
            $context['request'],
            'curl-multi',
            $body,
            curl_errno($context['handle']),
            $context['headerCollector']->error()
                ?? $context['bodyCollector']->error()
                ?? curl_error($context['handle']),
            $info,
            $context['headerCollector']->headers(),
            publishBufferedDownload: false,
        );

        $effectiveUrl = $info !== false ? self::normalizeEffectiveUrl($info['url']) : '';
        if ($effectiveUrl !== '') {
            try {
                RequestSecurityGuard::assertHostAllowed($context['request'], $effectiveUrl);
            } catch (InvalidArgumentException $exception) {
                $result = CommunicationResult::failure(
                    $exception->getMessage(),
                    $result->statusCode,
                    $result->response,
                    $result->metadata,
                );
            }
        }

        $result = CurlResultFactory::publishBufferedDownload($context['request'], $result);
        if (!$result->successful) {
            $context['bodyCollector']->abort();

            return $result;
        }

        $commitError = $context['bodyCollector']->commit();
        if ($commitError !== null) {
            return CommunicationResult::failure(
                $commitError,
                $result->statusCode,
                $result->response,
                $result->metadata,
            );
        }

        return $result;
    }

    /**
     * @param array<int|string, HttpRequest> $requests
     * @param array<int|string, CommunicationResult> $results
     *
     * @throws \InvalidArgumentException
     */
    private function finishPool(
        array $requests,
        array $results,
        float $startedAt,
        bool $stoppedScheduling,
        bool $cancelled,
        bool $deadlineExceeded,
    ): PoolResult {
        $pool = new PoolResult($results, [
            'duration_ms' => (int) (($this->clock->monotonic() - $startedAt) * 1000.0),
            'stopped_scheduling' => $stoppedScheduling,
            'cancelled' => $cancelled,
            'deadline_exceeded' => $deadlineExceeded,
        ]);

        $this->events->dispatch('http.pool.finish', [
            'request_count' => count($requests),
            'successful_count' => $pool->successfulCount(),
            'failed_count' => $pool->failedCount(),
            'duration_ms' => $pool->metadata['duration_ms'],
            'stopped_scheduling' => $stoppedScheduling,
            'cancelled' => $cancelled,
            'deadline_exceeded' => $deadlineExceeded,
            'transport' => 'curl-multi',
        ]);

        return $pool;
    }

    /**
     * @param list<int|string> $keys
     * @param array<int|string, CommunicationResult> $results
     * @return array<int|string, CommunicationResult>
     */
    private function orderResults(array $keys, array $results): array
    {
        $ordered = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $results)) {
                $ordered[$key] = $results[$key];
            }
        }

        return $ordered;
    }

    /**
     * @param array<int|string, CommunicationResult> $results
     * @return array{handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector}|null
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function prepareContext(
        \CurlMultiHandle $multiHandle,
        CurlHandleConfigurator $configurator,
        HttpRequest $request,
        array &$results,
        int|string $index,
    ): ?array {
        $prepared = $request->prepareForTransport();

        try {
            // pinnedResolution() validates the destination, including host policy,
            // before returning any strict DNS pin. Do not repeat that admission.
            $pinnedResolution = RequestSecurityGuard::pinnedResolution($prepared, $prepared->buildUrl());
            if ($prepared->options->followRedirects) {
                throw new InvalidArgumentException(
                    'Concurrent HTTP requests do not follow redirects; use CurlTransport for manually validated redirect chains.',
                );
            }
        } catch (InvalidArgumentException $exception) {
            UploadHandleManager::cleanup($prepared);
            $results[$index] = CommunicationResult::failure(
                $exception->getMessage(),
                metadata: ['transport' => 'curl-multi'],
            );

            return null;
        }

        $handle = curl_init();
        if ($handle === false) {
            UploadHandleManager::cleanup($prepared);
            $results[$index] = CommunicationResult::failure(
                'Unable to initialize cURL handle.',
                metadata: ['transport' => 'curl-multi'],
            );

            return null;
        }

        $collector = new ResponseHeaderCollector(
            $prepared->options->maxResponseHeaderBytes,
            $prepared->options->maxResponseHeaderCount,
        );
        $bodyCollector = new ResponseBodyCollector($prepared, $collector);

        try {
            $prepared = $configurator->configure($handle, $prepared, $collector, $bodyCollector, $pinnedResolution);
        } catch (InvalidArgumentException $exception) {
            $bodyCollector->abort();
            UploadHandleManager::cleanup($prepared);
            unset($handle);
            $results[$index] = CommunicationResult::failure(
                $exception->getMessage(),
                metadata: ['transport' => 'curl-multi'],
            );

            return null;
        }

        $this->events->dispatch('http.request.start', [
            'method' => $prepared->method->value,
            'url' => HttpRedactor::redactUrl($prepared->buildUrl(), $prepared->sensitiveQueryNames()),
            'headers' => HttpRedactor::redactHeaders($prepared->headers->all(), $prepared->sensitiveHeaderNames()),
            'transport' => 'curl-multi',
        ]);

        $status = curl_multi_add_handle($multiHandle, $handle);
        if ($status !== CURLM_OK) {
            $bodyCollector->abort();
            UploadHandleManager::cleanup($prepared);
            unset($handle);
            $results[$index] = CommunicationResult::failure(
                sprintf('Unable to add request to cURL multi handle (%d).', $status),
                metadata: ['transport' => 'curl-multi'],
            );

            return null;
        }

        return [
            'handle' => $handle,
            'request' => $prepared,
            'headerCollector' => $collector,
            'bodyCollector' => $bodyCollector,
        ];
    }

    /**
     * @param array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector} $context
     */
    private function releaseContext(\CurlMultiHandle $multiHandle, array $context): void
    {
        UploadHandleManager::cleanup($context['request']);
        curl_multi_remove_handle($multiHandle, $context['handle']);
    }

    /**
     * @param array<int|string, HttpRequest> $requests
     * @param list<int|string> $keys
     * @param array<int|string, CommunicationResult> $results
     * @param array<int, array{key:int|string, handle:\CurlHandle, request:HttpRequest, headerCollector:ResponseHeaderCollector, bodyCollector:ResponseBodyCollector}> $contexts
     * @return array{next_index:int, stopped:bool, cancelled:bool}
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function scheduleAvailable(
        \CurlMultiHandle $multiHandle,
        CurlHandleConfigurator $configurator,
        array $requests,
        array $keys,
        int $nextIndex,
        int $maxConcurrency,
        array &$results,
        array &$contexts,
        bool $stopOnFailure,
        ?CancellationSignal $cancellation,
        bool $stoppedScheduling,
    ): array {
        if ($stoppedScheduling) {
            return ['next_index' => $nextIndex, 'stopped' => false, 'cancelled' => false];
        }

        $total = count($keys);

        while ($nextIndex < $total && count($contexts) < $maxConcurrency) {
            if ($cancellation?->isRequested() === true) {
                return ['next_index' => $nextIndex, 'stopped' => true, 'cancelled' => true];
            }

            $key = $keys[$nextIndex];
            $nextIndex++;
            $context = $this->prepareContext(
                $multiHandle,
                $configurator,
                $requests[$key],
                $results,
                $key,
            );

            if ($context === null) {
                if ($stopOnFailure && isset($results[$key]) && !$results[$key]->successful) {
                    return ['next_index' => $nextIndex, 'stopped' => true, 'cancelled' => false];
                }

                continue;
            }

            $contexts[spl_object_id($context['handle'])] = [
                'key' => $key,
                ...$context,
            ];
        }

        return ['next_index' => $nextIndex, 'stopped' => false, 'cancelled' => false];
    }
}
