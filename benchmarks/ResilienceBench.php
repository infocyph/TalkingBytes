<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Benchmarks;

use Infocyph\TalkingBytes\Core\Support\Clock;
use Infocyph\TalkingBytes\Resilience\CircuitBreaker;
use Infocyph\TalkingBytes\Resilience\RateLimiter;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;

final class ResilienceBench
{
    private CircuitBreaker $breaker;

    private RateLimiter $limiter;

    /** @throws \InvalidArgumentException */
    public function __construct()
    {
        $clock = Clock::fixed(1000.0);
        $this->breaker = new CircuitBreaker(clock: $clock);
        $this->limiter = new RateLimiter(100_000, 1, $clock);
    }

    /** @throws \RuntimeException */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchClosedCircuit(): void
    {
        $this->breaker->assertCanProceed();
    }

    /**
     * @throws \RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    #[Iterations(5)]
    #[Revs(1000)]
    public function benchTokenBucket(): void
    {
        $this->limiter->assertCanProceed();
    }
}
