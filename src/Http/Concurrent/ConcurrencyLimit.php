<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Http\Concurrent;

use InvalidArgumentException;

final readonly class ConcurrencyLimit
{
    /** @throws InvalidArgumentException */
    public function __construct(public int $value)
    {
        self::assertValid($this->value);
    }

    /**
     * @internal Shared pool admission invariant.
     *
     * @throws InvalidArgumentException
     */
    public static function assertValid(int $value): void
    {
        if ($value < 1) {
            throw new InvalidArgumentException('Concurrency limit must be at least 1.');
        }
    }
}
