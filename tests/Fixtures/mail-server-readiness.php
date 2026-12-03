<?php

declare(strict_types=1);

use PHPUnit\Framework\SkippedWithMessageException;

/**
 * @param resource $process
 * @param array<int, resource|null> $pipes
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
 */
function talkingBytesAssertMailServerRunning(mixed $process, array $pipes, string $readyPath, string $protocol): void
{
    if (proc_get_status($process)['running']) {
        return;
    }

    $stderr = is_resource($pipes[2] ?? null) ? (string) stream_get_contents($pipes[2]) : '';
    $reportPath = dirname($readyPath).'/report.json';
    if (is_file($reportPath)) {
        $report = json_decode((string) file_get_contents($reportPath), true);
        $mismatches = is_array($report) ? ($report['mismatches'] ?? null) : null;
        $mismatch = is_array($mismatches) ? ($mismatches[0] ?? null) : null;
        if (is_string($mismatch) && str_contains($mismatch, 'bind failed')) {
            throw new SkippedWithMessageException('TCP socket bind is unavailable in this environment.');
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
        $ready = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }

    $port = is_array($ready) ? ($ready['port'] ?? null) : null;

    return is_int($port) && $port > 0 && $port <= 65535 ? $port : null;
}
