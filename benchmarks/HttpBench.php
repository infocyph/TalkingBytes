<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Benchmarks;

use Closure;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeCapabilities;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\TalkingBytes\Core\Result\CommunicationResult;
use Infocyph\TalkingBytes\Http\Contract\HttpMiddleware;
use Infocyph\TalkingBytes\Http\Contract\HttpTransport;
use Infocyph\TalkingBytes\Http\Cookie\CookieJar;
use Infocyph\TalkingBytes\Http\HttpClient;
use Infocyph\TalkingBytes\Http\HttpClientConfig;
use Infocyph\TalkingBytes\Http\HttpClientFactory;
use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\Support\HeaderBag;
use Infocyph\TalkingBytes\Http\Support\QueryParams;
use Infocyph\TalkingBytes\Http\Testing\FakeHttpTransport;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;

final class HttpBench
{
    private HttpClient $client;

    private HttpClient $cookieClient;

    private HttpClient $fakeClient;

    private HttpRequest $request;

    /** @var array<string, mixed> */
    private array $resolvedConfig;

    private RuntimeContext $runwireRuntime;

    private HttpClientConfig $typedResolvedConfig;

    /** @throws \InvalidArgumentException */
    public function __construct()
    {
        $middleware = new class implements HttpMiddleware {
            #[\Override]
            public function handle(HttpRequest $request, Closure $next): CommunicationResult
            {
                return $next($request);
            }
        };
        $transport = new class implements HttpTransport {
            #[\Override]
            public function send(HttpRequest $request): CommunicationResult
            {
                return CommunicationResult::success(response: $request);
            }
        };
        $this->client = HttpClient::using($transport)
            ->withMiddleware($middleware)
            ->withMiddleware($middleware)
            ->withMiddleware($middleware);
        $this->fakeClient = HttpClient::using(new FakeHttpTransport());
        $this->cookieClient = HttpClient::using(new FakeHttpTransport())
            ->withCookieJar(new CookieJar());
        $this->resolvedConfig = [
            'timeoutSeconds' => 5,
            'defaultHeaders' => ['Accept' => 'application/json'],
            'auth' => ['driver' => 'bearer', 'token' => 'bench-token'],
            'cookies' => ['enabled' => true],
            'retry' => ['enabled' => true, 'attempts' => 2, 'base_delay_ms' => 0],
            'rate_limit' => ['enabled' => true, 'max_requests' => 100000, 'per_seconds' => 1],
            'circuit_breaker' => ['enabled' => true, 'failure_threshold' => 5, 'cool_down_seconds' => 30],
            'idempotency' => ['enabled' => true, 'header' => 'Idempotency-Key'],
        ];
        $this->typedResolvedConfig = HttpClientConfig::fromArray($this->resolvedConfig);
        $this->runwireRuntime = RuntimeContext::fromCapabilities(
            new RuntimeCapabilities(
                driver: RuntimeDriver::NATIVE,
                persistentProcess: true,
                persistentApplication: true,
                ownsEventLoop: false,
                runwireLoopAvailable: false,
                supportsAsyncIo: false,
                supportsRunwireCoroutines: false,
            ),
            mode: 'native',
            concurrent: false,
        );
        $this->request = HttpRequest::post('https://api.example.com/v1/orders?existing=1#frag')
            ->header('X-App', 'TalkingBytes')
            ->header('X-Trace', 'bench-123')
            ->json([
                'order_id' => 1001,
                'customer' => [
                    'id' => 2002,
                    'segment' => 'enterprise',
                ],
                'lines' => [
                    ['sku' => 'sku-1', 'qty' => 2],
                    ['sku' => 'sku-2', 'qty' => 1],
                ],
            ])
            ->queries([
                'page' => 2,
                'include' => ['payments', 'shipments'],
                'active' => true,
            ])
            ->withBearerToken('token-123')
            ->withApiKeyHeader('X-Api-Key', 'key-456');
    }

    /** @throws \InvalidArgumentException */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchApplyAuthenticators(): void
    {
        $this->request->applyAuthenticators();
    }

    #[Iterations(5)]
    #[Revs(1000)]
    public function benchBuildUrl(): string
    {
        return $this->request->buildUrl();
    }

    /** @throws \InvalidArgumentException */
    #[Iterations(5)]
    #[Revs(500)]
    public function benchCookieEnabledFakeSend(): void
    {
        $this->cookieClient->send($this->request);
    }

    /** @throws \InvalidArgumentException */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchFakeTransportSend(): void
    {
        $this->fakeClient->send($this->request);
    }

    /** @throws \InvalidArgumentException */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchHeaderBag(): void
    {
        new HeaderBag(['Accept' => 'application/json', 'X-Trace' => ['one', 'two']]);
    }

    /** @throws \InvalidArgumentException */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchImmutableClientConstruction(): void
    {
        HttpClient::using(new FakeHttpTransport());
    }

    /** @throws \InvalidArgumentException */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchMiddlewarePipeline(): void
    {
        $this->client->send($this->request);
    }

    /** @throws \InvalidArgumentException */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchOrderedQueryParams(): void
    {
        new QueryParams(['a' => [1, 2], 'active' => true]);
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchPrepareRequest(): void
    {
        $this->request->prepareForTransport();
    }

    /** @throws \InvalidArgumentException */
    #[Iterations(5)]
    #[Revs(250)]
    public function benchResolvedFactoryConstruction(): void
    {
        (new HttpClientFactory())->fromArray($this->resolvedConfig, new FakeHttpTransport());
    }

    /** @throws \InvalidArgumentException */
    #[Iterations(5)]
    #[Revs(250)]
    public function benchResolvedTypedFactoryConstruction(): void
    {
        (new HttpClientFactory())->fromConfig(
            $this->typedResolvedConfig,
            $this->resolvedConfig,
            new FakeHttpTransport(),
        );
    }

    /**
     * @throws \LogicException
     *
     * @throws \RuntimeException
     */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchRunwireBoundFactoryConstruction(): void
    {
        (new HttpClientFactory())->withRunwire($this->runwireRuntime);
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \LogicException
     *
     * @throws \RuntimeException
     */
    #[Iterations(5)]
    #[Revs(250)]
    public function benchRunwireBoundResolvedFactoryConstruction(): void
    {
        (new HttpClientFactory())
            ->withRunwire($this->runwireRuntime)
            ->fromConfig(
                $this->typedResolvedConfig,
                $this->resolvedConfig,
                new FakeHttpTransport(),
            );
    }

    #[Iterations(5)]
    #[Revs(1000)]
    public function benchUnboundFactoryConstruction(): HttpClientFactory
    {
        return new HttpClientFactory();
    }
}
