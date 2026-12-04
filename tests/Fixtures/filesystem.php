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

/**
 * @throws RuntimeException
 */
function talkingBytesFixturePath(string $path, string $fixture): string
{
    [$prefix, $names] = match ($fixture) {
        'spool-legacy' => ['tb-spool-', ['claimed', 'first.json', 'second.json', 'crash.json']],
        'spool' => ['tb-workers-', ['inbox', 'processing', 'hold.marker', 'crash.marker', 'hold-first.json', 'hold-second.json', 'crash-first.json', 'crash-second.json']],
        'concurrent-http' => ['talkingbytes-http-multi-', ['scenario.json', 'ready.json', 'report.json']],
        'proxy' => ['tb-http-proxy-', ['ready.json', 'report.json', 'single.json', 'multi.json']],
        default => throw new RuntimeException('Unknown fixture path family.'),
    };
    $temp = realpath(sys_get_temp_dir());
    $root = realpath(dirname($path));
    $name = basename($path);
    $suffix = $fixture === 'spool-legacy' ? '(?:process|crash)-[0-9a-f]{12}' : '[0-9a-f]{12}';
    if ($temp === false || $root === false || dirname($root) !== $temp
        || preg_match('/^' . preg_quote($prefix, '/') . $suffix . '$/D', basename($root)) !== 1
        || !in_array($name, $names, true)) {
        throw new RuntimeException('Fixture path must stay inside its owned temporary directory.');
    }

    $target = $root . DIRECTORY_SEPARATOR . $name;
    if (is_link($target)) {
        throw new RuntimeException('Fixture paths must not be symbolic links.');
    }

    return $target;
}

/** @return array<array-key, mixed>|null */
function talkingBytesFixtureJsonArray(mixed $value): ?array
{
    return is_array($value) ? $value : null;
}

function talkingBytesFixturePort(mixed $value): ?int
{
    return is_int($value) && $value > 0 && $value <= 65535 ? $value : null;
}

function talkingBytesFixtureString(mixed $value): ?string
{
    return is_string($value) ? $value : null;
}
