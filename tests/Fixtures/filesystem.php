<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

/** @return list<string> */
function talkingBytesFixtureGlob(string $pattern): array
{
    $paths = glob($pattern);
    Assert::assertIsArray($paths);

    return $paths;
}
