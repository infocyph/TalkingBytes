<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Http\Concurrent;

use InvalidArgumentException;

final readonly class ConcurrencyLimit
{
    /** @throws InvalidArgumentException */
    public function __construct(public int $value)
    {
        if ($this->value < 1) {
            throw new InvalidArgumentException('Concurrency limit must be at least 1.');
        }
    }
}
