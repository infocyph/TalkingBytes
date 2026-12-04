<?php

declare(strict_types=1);

/**
 * @return resource
 *
 * @throws RuntimeException
 */
function talkingBytesMailboxFixtureSocket(string $buffer): mixed
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    if ($pair === false) {
        throw new RuntimeException('Unable to allocate mailbox fixture socket pair.');
    }

    [$stream, $peer] = $pair;
    $initialized = false;
    try {
        if (fwrite($peer, $buffer) !== strlen($buffer) || !stream_set_timeout($stream, 1)) {
            throw new RuntimeException('Unable to initialize mailbox fixture socket.');
        }
        $initialized = true;

        return $stream;
    } finally {
        fclose($peer);
        if (!$initialized) {
            fclose($stream);
        }
    }
}
