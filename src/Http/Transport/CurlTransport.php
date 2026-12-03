<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Http\Transport;

use Infocyph\TalkingBytes\Core\Event\BestEffortEventDispatcher;
use Infocyph\TalkingBytes\Core\Event\EventDispatcher;
use Infocyph\TalkingBytes\Core\Event\NullEventDispatcher;
use Infocyph\TalkingBytes\Core\Result\CommunicationResult;
use Infocyph\TalkingBytes\Core\Support\Clock;
use Infocyph\TalkingBytes\Core\Support\ObservabilitySanitizer;
use Infocyph\TalkingBytes\Http\Contract\HttpTransport;
use Infocyph\TalkingBytes\Http\Cookie\CookieJar;
use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\HttpResponse;
use Infocyph\TalkingBytes\Http\Internal\CurlHandleConfigurator;
use Infocyph\TalkingBytes\Http\Internal\CurlResultFactory;
use Infocyph\TalkingBytes\Http\Internal\RedirectResolver;
use Infocyph\TalkingBytes\Http\Internal\RequestSecurityGuard;
use Infocyph\TalkingBytes\Http\Internal\ResponseBodyCollector;
use Infocyph\TalkingBytes\Http\Internal\ResponseHeaderCollector;
use Infocyph\TalkingBytes\Http\Internal\UploadHandleManager;
use Infocyph\TalkingBytes\Http\Support\HttpRedactor;
use InvalidArgumentException;
use Throwable;

final readonly class CurlTransport implements HttpTransport
{
    private Clock $clock;

    private EventDispatcher $events;

    public function __construct(?EventDispatcher $events = null, ?Clock $clock = null)
    {
        $this->events = new BestEffortEventDispatcher($events ?? new NullEventDispatcher());
        $this->clock = $clock ?? Clock::system();
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function send(HttpRequest $request): CommunicationResult
    {
        $request = $this->prepareCookieContext($request);
        $request = $this->applyCookiesForHop($request, $request->buildUrl())->prepareForTransport();
        $startedAt = $this->clock->monotonic();
        $this->dispatchStartEvent($request, $request->buildUrl());
        $current = $request;
        $visited = [];
        $redirects = 0;

        while (true) {
            $url = $current->buildUrl();
            $loopKey = preg_replace('/#.*$/', '', $url) ?? $url;
            if (isset($visited[$loopKey])) {
                $result = CommunicationResult::failure('HTTP redirect loop detected.', metadata: ['transport' => 'curl']);

                break;
            }
            $visited[$loopKey] = true;

            $result = $this->executeSingle($current, $url);
            $response = $result->response;
            if ($response instanceof HttpResponse) {
                $this->storeResponseCookies($current, $response, $url);
            }

            $location = $this->redirectLocation($current, $response);
            if ($location === null || !$response instanceof HttpResponse) {
                break;
            }

            $next = $this->advanceRedirect($current, $url, $location, $redirects, $response);
            if ($next instanceof CommunicationResult) {
                $result = $next;

                break;
            }

            $current = $next;

            $redirects++;
        }

        $result = CurlResultFactory::publishBufferedDownload($current, $result);
        $this->dispatchResultEvents($current, $result, $startedAt);

        if ($this->cookieJar($current) === null) {
            return $result;
        }

        return new CommunicationResult(
            $result->successful,
            $result->statusCode,
            $result->error,
            $result->response,
            [...$result->metadata, '_cookie_provenance_managed' => true],
        );
    }

    /** @throws \Throwable */
    private function advanceRedirect(
        HttpRequest $request,
        string $url,
        string $location,
        int $redirects,
        HttpResponse $response,
    ): HttpRequest|CommunicationResult {
        $status = $response->statusCode;
        if (!is_int($status)) {
            return CommunicationResult::failure('HTTP redirect status is unavailable.', response: $response);
        }
        if ($redirects >= $request->options->maxRedirects) {
            return CommunicationResult::failure(
                sprintf('HTTP redirect limit exceeded (%d).', $request->options->maxRedirects),
                $status,
                $response,
                ['transport' => 'curl'],
            );
        }

        try {
            $nextUrl = RedirectResolver::resolve($url, $location);
            $this->assertRedirectScheme($request, $url, $nextUrl);
            $sameOrigin = $this->sameOrigin($url, $nextUrl);
            $next = $request->redirectedTo($nextUrl, $status, $sameOrigin);
            $next = $this->applyCookiesForHop($next, $nextUrl)->prepareForTransport();
            RequestSecurityGuard::assertHostAllowed($next, $nextUrl);

            return $next;
        } catch (InvalidArgumentException $exception) {
            return CommunicationResult::failure(
                $exception->getMessage(),
                $status,
                $response,
                ['transport' => 'curl'],
            );
        }
    }

    /** @throws \InvalidArgumentException */
    private function applyCookiesForHop(HttpRequest $request, string $url): HttpRequest
    {
        $jar = $this->cookieJar($request);
        if ($jar === null) {
            return $request;
        }

        $request = $request->withoutHeader('Cookie');
        $originUrl = $request->metadata['_cookie_origin_url'] ?? null;
        $originHeader = $this->cookieHeaderFromMetadata($request->metadata['_cookie_origin_header'] ?? null);
        if (is_string($originUrl) && $this->sameOrigin($originUrl, $url) && $originHeader !== null) {
            $request = $request->header('Cookie', $originHeader);
        }

        return $jar->applyToRequest($request);
    }

    /** @throws \InvalidArgumentException */
    private function assertRedirectScheme(HttpRequest $request, string $from, string $to): void
    {
        $fromScheme = strtolower((string) parse_url($from, PHP_URL_SCHEME));
        $toScheme = strtolower((string) parse_url($to, PHP_URL_SCHEME));
        if ($fromScheme === 'https' && $toScheme === 'http'
            && ($request->metadata['allow_https_downgrade_redirect'] ?? false) !== true
        ) {
            throw new InvalidArgumentException('HTTPS to HTTP redirects are blocked by default.');
        }
    }

    /**
     * @param array<string, mixed>|false $info
     */
    private function buildExecutionResult(
        HttpRequest $request,
        mixed $rawBody,
        ResponseBodyCollector $bodyCollector,
        ?string $streamFinalizeError,
        int $errno,
        string $error,
        array|false $info,
        ResponseHeaderCollector $headerCollector,
    ): CommunicationResult {
        $body = is_string($rawBody) ? $rawBody : $bodyCollector->responseBody();

        if ($streamFinalizeError !== null) {
            return CommunicationResult::failure(
                $streamFinalizeError,
                metadata: ['curl' => is_array($info) ? $info : [], 'transport' => 'curl'],
            );
        }

        return CurlResultFactory::fromExecution(
            $request,
            'curl',
            $body,
            $errno,
            $headerCollector->error() ?? $bodyCollector->error() ?? $error,
            $info,
            $headerCollector->headers(),
            publishBufferedDownload: false,
        );
    }

    private function cancellationFailure(HttpRequest $request): ?CommunicationResult
    {
        if ($request->cancellationSignal()?->isRequested() !== true) {
            return null;
        }

        return CommunicationResult::failure(
            'HTTP operation cancelled.',
            metadata: [
                'cancelled' => true,
                'transport' => 'curl',
            ],
        );
    }

    private function cleanupUploadHandle(HttpRequest $request): void
    {
        UploadHandleManager::cleanup($request);
    }

    /**
     * @return array{request: HttpRequest, headerCollector: ResponseHeaderCollector, bodyCollector: ResponseBodyCollector}|CommunicationResult
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function configureHandle(
        \CurlHandle $handle,
        HttpRequest $request,
        ?string $pinnedResolution,
    ): array|CommunicationResult {
        $headerCollector = new ResponseHeaderCollector(
            $request->options->maxResponseHeaderBytes,
            $request->options->maxResponseHeaderCount,
        );
        $bodyCollector = new ResponseBodyCollector($request, $headerCollector);

        try {
            $configurator = new CurlHandleConfigurator();
            $request = $configurator->configure($handle, $request, $headerCollector, $bodyCollector, $pinnedResolution);
        } catch (InvalidArgumentException $exception) {
            $bodyCollector->abort();

            return CommunicationResult::failure($exception->getMessage(), metadata: ['transport' => 'curl']);
        }

        return [
            'request' => $request,
            'headerCollector' => $headerCollector,
            'bodyCollector' => $bodyCollector,
        ];
    }

    /**
     * @return string|list<string>|null
     */
    private function cookieHeaderFromMetadata(mixed $value): string|array|null
    {
        if (is_string($value)) {
            return $value;
        }

        if (!is_array($value)) {
            return null;
        }

        $headers = [];
        foreach ($value as $header) {
            if (!is_string($header)) {
                return null;
            }

            $headers[] = $header;
        }

        return $headers === [] ? null : $headers;
    }

    private function cookieJar(HttpRequest $request): ?CookieJar
    {
        $jar = $request->metadata['_cookie_jar'] ?? null;

        return $jar instanceof CookieJar ? $jar : null;
    }

    private function deadlineFailure(HttpRequest $request): ?CommunicationResult
    {
        if ($request->operationDeadline()?->expired() !== true) {
            return null;
        }

        return CommunicationResult::failure(
            'HTTP operation deadline exceeded.',
            metadata: [
                'deadline_exceeded' => true,
                'transport' => 'curl',
            ],
        );
    }

    /** @throws \InvalidArgumentException */
    private function dispatchResultEvents(HttpRequest $request, CommunicationResult $result, float $startedAt): void
    {
        $payload = [
            'method' => $request->method->value,
            'url' => HttpRedactor::redactUrl($request->buildUrl(), $request->sensitiveQueryNames()),
            'status' => $result->statusCode,
            'successful' => $result->successful,
            'duration_ms' => (int) (($this->clock->monotonic() - $startedAt) * 1000.0),
            'transport' => 'curl',
        ];

        if ($result->successful) {
            $this->events->dispatch('http.request.finish', $payload);

            return;
        }

        $this->events->dispatch('http.request.failed', [
            ...$payload,
            'failure_category' => ObservabilitySanitizer::resultContext($result)['failure_category'] ?? 'transport_error',
        ]);
    }

    private function dispatchStartEvent(HttpRequest $request, string $url): void
    {
        $this->events->dispatch('http.request.start', [
            'method' => $request->method->value,
            'url' => HttpRedactor::redactUrl($url, $request->sensitiveQueryNames()),
            'headers' => HttpRedactor::redactHeaders($request->headers->all(), $request->sensitiveHeaderNames()),
            'transport' => 'curl',
        ]);
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function executeSingle(HttpRequest $resolvedRequest, string $url): CommunicationResult
    {
        $preflightFailure = $this->executionPreflightFailure($resolvedRequest);
        if ($preflightFailure !== null) {
            return $preflightFailure;
        }

        try {
            $pinnedResolution = RequestSecurityGuard::pinnedResolution($resolvedRequest, $url);
        } catch (InvalidArgumentException $exception) {
            return CommunicationResult::failure($exception->getMessage(), metadata: ['transport' => 'curl']);
        }

        $preflightFailure = $this->executionPreflightFailure($resolvedRequest);
        if ($preflightFailure !== null) {
            return $preflightFailure;
        }

        $handle = curl_init();
        if ($handle === false) {
            return CommunicationResult::failure('Unable to initialize cURL handle.', metadata: ['transport' => 'curl']);
        }

        $configured = $this->configureHandle($handle, $resolvedRequest, $pinnedResolution);
        if ($configured instanceof CommunicationResult) {
            unset($handle);

            return $configured;
        }

        $resolvedRequest = $configured['request'];
        $headerCollector = $configured['headerCollector'];
        $bodyCollector = $configured['bodyCollector'];

        $rawBody = false;
        $errno = 0;
        $error = '';
        $info = false;
        $executionError = null;

        try {
            $rawBody = curl_exec($handle);
            $errno = curl_errno($handle);
            $error = curl_error($handle);
            $info = curl_getinfo($handle);
        } catch (Throwable $throwable) {
            $executionError = $throwable;
        } finally {
            $streamFinalizeError = $bodyCollector->finalize();
            $this->cleanupUploadHandle($resolvedRequest);
            unset($handle);
        }

        if ($executionError !== null) {
            return CommunicationResult::failure(
                'cURL request failed: ' . $executionError->getMessage(),
                metadata: ['transport' => 'curl', 'exception' => $executionError::class],
            );
        }

        $preflightFailure = $this->executionPreflightFailure($resolvedRequest);
        if ($preflightFailure !== null) {
            $bodyCollector->abort();

            return $preflightFailure;
        }

        $result = $this->buildExecutionResult(
            $resolvedRequest,
            $rawBody,
            $bodyCollector,
            $streamFinalizeError,
            $errno,
            $error,
            $info,
            $headerCollector,
        );

        if (!$result->successful) {
            $bodyCollector->abort();

            return $result;
        }

        $commitError = $bodyCollector->commit();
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

    private function executionPreflightFailure(HttpRequest $request): ?CommunicationResult
    {
        return $this->cancellationFailure($request) ?? $this->deadlineFailure($request);
    }

    /** @throws \InvalidArgumentException */
    private function prepareCookieContext(HttpRequest $request): HttpRequest
    {
        if ($this->cookieJar($request) === null || array_key_exists('_cookie_origin_url', $request->metadata)) {
            return $request;
        }

        return $request->metadata([
            ...$request->metadata,
            '_cookie_origin_url' => $request->buildUrl(),
            '_cookie_origin_header' => $request->headers->get('Cookie'),
        ]);
    }

    private function redirectLocation(HttpRequest $request, mixed $response): ?string
    {
        if (!$request->options->followRedirects || !$response instanceof HttpResponse) {
            return null;
        }

        if (!in_array($response->statusCode, [301, 302, 303, 307, 308], true)) {
            return null;
        }

        $location = $response->header('Location');
        if (is_array($location)) {
            $location = $location[0] ?? null;
        }

        return is_string($location) && $location !== '' ? $location : null;
    }

    private function sameOrigin(string $first, string $second): bool
    {
        $firstScheme = strtolower((string) parse_url($first, PHP_URL_SCHEME));
        $secondScheme = strtolower((string) parse_url($second, PHP_URL_SCHEME));
        $firstHost = strtolower((string) parse_url($first, PHP_URL_HOST));
        $secondHost = strtolower((string) parse_url($second, PHP_URL_HOST));
        $firstPort = parse_url($first, PHP_URL_PORT);
        $secondPort = parse_url($second, PHP_URL_PORT);
        if ($firstPort === false || $secondPort === false) {
            return false;
        }

        $firstPort ??= $firstScheme === 'https' ? 443 : 80;
        $secondPort ??= $secondScheme === 'https' ? 443 : 80;

        return $firstScheme === $secondScheme && $firstHost === $secondHost && $firstPort === $secondPort;
    }

    private function storeResponseCookies(HttpRequest $request, HttpResponse $response, string $url): void
    {
        $this->cookieJar($request)?->storeFromResponse($response, $url);
    }
}
