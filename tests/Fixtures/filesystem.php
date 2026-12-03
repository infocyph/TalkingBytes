<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

/** @return list<non-empty-string> */
function talkingBytesFixtureGlob(string $pattern): array
{
    $paths = glob($pattern);
    Assert::assertIsArray($paths);

    return $paths;
}
