<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

function talkingBytesOpenSslOutput(mixed $value): string
{
    Assert::assertIsString($value);

    return $value;
}
