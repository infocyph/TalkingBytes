<?php

declare(strict_types=1);

require_once __DIR__ . '/filesystem.php';

/**
 * @param resource $process
 * @param array<int, resource|null> $pipes
 *
 * @throws \RuntimeException
 */
function talkingBytesWaitForMailReadyPort(string $readyPath, mixed $process, array $pipes, string $protocol): int
{
    $deadline = microtime(true) + 5.0;

    while (!is_file($readyPath) && microtime(true) < $deadline) {
        talkingBytesAssertMailServerRunning($process, $pipes, $readyPath, $protocol);
        usleep(10000);
    }

    if (!is_file($readyPath)) {
        throw new RuntimeException('Fake ' . $protocol . ' server did not become ready in time.');
    }

    while (microtime(true) < $deadline) {
        $port = talkingBytesReadMailReadyPort($readyPath);
        if ($port !== null) {
            return $port;
        }
        usleep(10000);
    }

    throw new RuntimeException('Fake ' . $protocol . ' server reported an invalid port.');
}

/**
 * @param resource $process
 * @param array<int, resource|null> $pipes
 *
 * @throws \RuntimeException
 */
function talkingBytesAssertMailServerRunning(mixed $process, array $pipes, string $readyPath, string $protocol): void
{
    if (proc_get_status($process)['running']) {
        return;
    }

    $errorPipe = $pipes[2] ?? null;
    $stderr = is_resource($errorPipe) ? (string) stream_get_contents($errorPipe) : '';
    $reportPath = dirname($readyPath).'/report.json';
    if (is_file($reportPath)) {
        $report = talkingBytesFixtureJsonArray(json_decode((string) file_get_contents($reportPath), true));
        $mismatches = talkingBytesFixtureJsonArray($report['mismatches'] ?? null);
        $mismatch = talkingBytesFixtureString($mismatches[0] ?? null);
        if (is_string($mismatch) && str_contains($mismatch, 'bind failed')) {
            throw new RuntimeException('TCP socket bind is unavailable in this environment: ' . $mismatch);
        }
    }

    throw new RuntimeException('Fake ' . $protocol . ' server exited early: '.trim($stderr));
}

function talkingBytesReadMailReadyPort(string $readyPath): ?int
{
    $raw = file_get_contents($readyPath);
    if ($raw === false || $raw === '') {
        return null;
    }

    try {
        $ready = talkingBytesFixtureJsonArray(json_decode($raw, true, flags: JSON_THROW_ON_ERROR));
    } catch (JsonException) {
        return null;
    }

    return talkingBytesFixturePort($ready['port'] ?? null);
}
