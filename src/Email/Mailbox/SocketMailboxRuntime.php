<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\Mailbox;

use Infocyph\TalkingBytes\Core\Event\EventDispatcher;
use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Core\Support\Clock;
use Infocyph\TalkingBytes\Core\Support\OperationDeadline;
use Infocyph\TalkingBytes\Core\Support\StreamWaiter;
use Infocyph\TalkingBytes\Email\Exception\MailboxConnectionException;
use Throwable;

final class SocketMailboxRuntime
{
    /**
     * @param resource $connection
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     */
    public static function applyCommandTimeout(
        mixed $connection,
        OperationDeadline $deadline,
        string $protocol,
        string $direction,
    ): void {
        $remainingMicros = $deadline->remainingMicroseconds();
        if ($remainingMicros === 0) {
            throw self::commandDeadlineExceeded($protocol);
        }

        if (!stream_set_timeout(
            $connection,
            intdiv($remainingMicros, 1_000_000),
            $remainingMicros % 1_000_000,
        )) {
            throw new MailboxConnectionException(sprintf(
                'Unable to bound %s socket %s by the command deadline.',
                strtoupper($protocol),
                $direction,
            ));
        }
    }

    /** @throws \InvalidArgumentException */
    public static function commandDeadline(int $timeoutSeconds, Clock $clock, ?OperationDeadline $operationDeadline): OperationDeadline
    {
        $deadline = OperationDeadline::after((float) $timeoutSeconds, $clock);

        return $operationDeadline?->earliest($deadline) ?? $deadline;
    }

    /**
     * @return resource
     *
     * @throws MailboxConnectionException
     */
    public static function connect(
        string $host,
        int $port,
        int $timeoutSeconds,
        string $protocolLabel,
        bool $ssl,
        ?StreamWaiter $streamWaiter = null,
        ?OperationDeadline $deadline = null,
    ): mixed {
        if ($deadline?->expired() === true) {
            throw new MailboxConnectionException(sprintf(
                '%s connection deadline exceeded.',
                strtoupper($protocolLabel),
            ));
        }

        $targetHost = sprintf('%s://%s:%d', $ssl ? 'ssl' : 'tcp', $host, $port);
        $errno = 0;
        $errstr = '';
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'SNI_enabled' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);
        $connection = stream_socket_client(
            $targetHost,
            $errno,
            $errstr,
            $deadline === null
                ? (float) $timeoutSeconds
                : max(0.001, min((float) $timeoutSeconds, $deadline->remainingSeconds())),
            STREAM_CLIENT_CONNECT,
            $context,
        );
        if (!is_resource($connection)) {
            throw new MailboxConnectionException(sprintf(
                'Unable to connect to %s server: %s (%d)',
                $protocolLabel,
                $errstr,
                $errno,
            ));
        }

        if ($deadline?->expired() === true) {
            fclose($connection);

            throw new MailboxConnectionException(sprintf(
                '%s connection deadline exceeded.',
                strtoupper($protocolLabel),
            ));
        }

        stream_set_timeout($connection, $timeoutSeconds);
        if ($streamWaiter !== null && !stream_set_blocking($connection, false)) {
            fclose($connection);

            throw new MailboxConnectionException(sprintf(
                'Unable to configure %s socket for cooperative I/O.',
                $protocolLabel,
            ));
        }

        return $connection;
    }

    /**
     * @param array{host:string,port:int} $endpoint
     *
     * @throws \InvalidArgumentException
     */
    public static function dispatchFinish(
        string $protocol,
        string $command,
        string $status,
        int $startedAtMs,
        array $endpoint,
        ?EventDispatcher $events = null,
        ?Clock $clock = null,
    ): void {
        $runtimeClock = $clock ?? Clock::system();
        self::dispatch($events, 'mailbox.command.finish', [
            'protocol' => $protocol,
            'host' => $endpoint['host'],
            'port' => $endpoint['port'],
            'command' => $command,
            'status' => $status,
            'duration_ms' => (int) round(($runtimeClock->monotonic() * 1000.0) - (float) $startedAtMs),
        ]);
    }

    /**
     * @param array{host:string,port:int} $endpoint
     * @return array{command:string,duration_ms:int}
     *
     * @throws \InvalidArgumentException
     */
    public static function dispatchStart(
        string $protocol,
        string $command,
        array $endpoint,
        ?EventDispatcher $events = null,
        ?Clock $clock = null,
    ): array {
        $redactedCommand = MailboxCommandRedactor::redact($protocol, $command);
        $runtimeClock = $clock ?? Clock::system();
        self::dispatch($events, 'mailbox.command.start', [
            'protocol' => $protocol,
            'host' => $endpoint['host'],
            'port' => $endpoint['port'],
            'command' => $redactedCommand,
        ]);

        return [
            'command' => $redactedCommand,
            'duration_ms' => (int) round($runtimeClock->monotonic() * 1000.0),
        ];
    }

    /**
     * @param resource $connection
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     */
    public static function enableTls(
        mixed $connection,
        string $protocol,
        ?StreamWaiter $streamWaiter = null,
        ?OperationDeadline $deadline = null,
    ): void {
        if ($deadline?->expired() === true) {
            throw new MailboxConnectionException(sprintf(
                '%s TLS negotiation deadline exceeded.',
                strtoupper($protocol),
            ));
        }

        if ($deadline !== null) {
            $remainingMicros = $deadline->remainingMicroseconds();
            stream_set_timeout(
                $connection,
                intdiv($remainingMicros, 1_000_000),
                $remainingMicros % 1_000_000,
            );
        }

        if ($streamWaiter !== null && !stream_set_blocking($connection, true)) {
            throw new MailboxConnectionException(sprintf(
                'Unable to enter blocking mode for %s TLS negotiation.',
                strtoupper($protocol),
            ));
        }

        set_error_handler(
            static fn(): bool => true,
            E_WARNING,
        );

        try {
            $enabled = stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        } finally {
            restore_error_handler();

            if ($streamWaiter !== null && !stream_set_blocking($connection, false)) {
                throw new MailboxConnectionException(sprintf(
                    'Unable to restore cooperative %s socket mode after TLS negotiation.',
                    strtoupper($protocol),
                ));
            }
        }

        if ($enabled !== true) {
            throw new MailboxConnectionException(sprintf('Unable to enable TLS on %s socket.', strtoupper($protocol)));
        }
        if ($deadline?->expired() === true) {
            throw new MailboxConnectionException(sprintf(
                '%s TLS negotiation deadline exceeded.',
                strtoupper($protocol),
            ));
        }
    }

    /**
     * @param resource $connection
     * @param positive-int $maxLength
     *
     * @throws \Infocyph\TalkingBytes\Email\Exception\MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     */
    public static function readLine(
        mixed $connection,
        string $protocol,
        int $maxLength = 8192,
        ?StreamWaiter $streamWaiter = null,
        ?CancellationSignal $cancellation = null,
        ?OperationDeadline $deadline = null,
    ): string {
        if ($streamWaiter === null) {
            return self::readBlockingLine($connection, $protocol, $maxLength);
        }

        return self::readCooperativeLine(
            $connection,
            $protocol,
            $maxLength,
            $streamWaiter,
            $cancellation,
            $deadline,
        );
    }

    /** @throws MailboxConnectionException */
    public static function shouldStartTls(bool $required, bool $supported, string $protocol): bool
    {
        if ($supported) {
            return true;
        }

        if ($required) {
            throw new MailboxConnectionException(sprintf(
                '%s STARTTLS is required but not supported by server.',
                strtoupper($protocol),
            ));
        }

        return false;
    }

    /**
     * @param resource $connection
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     */
    public static function write(
        mixed $connection,
        string $value,
        string $protocol,
        ?StreamWaiter $streamWaiter = null,
        ?CancellationSignal $cancellation = null,
        ?OperationDeadline $deadline = null,
    ): void {
        $remaining = $value;
        while ($remaining !== '') {
            self::prepareWrite($connection, $protocol, $streamWaiter, $cancellation, $deadline);

            set_error_handler(
                static fn(): bool => true,
                E_NOTICE | E_WARNING,
            );

            try {
                $written = fwrite($connection, $remaining);
            } finally {
                restore_error_handler();
            }

            self::assertWriteAllowed($protocol, $cancellation, $deadline);
            if ($written === false) {
                throw self::writeFailure($connection, $protocol, $deadline);
            }
            if ($written === 0) {
                if ($streamWaiter !== null) {
                    continue;
                }

                throw self::writeFailure($connection, $protocol, $deadline);
            }

            $remaining = substr($remaining, $written);
        }
    }

    /** @throws MailboxConnectionException */
    private static function assertWriteAllowed(
        string $protocol,
        ?CancellationSignal $cancellation,
        ?OperationDeadline $deadline,
    ): void {
        if ($cancellation !== null && $cancellation->isRequested()) {
            throw self::readinessFailure($protocol, 'write', $cancellation, $deadline);
        }
        if ($deadline !== null && $deadline->expired()) {
            throw self::commandDeadlineExceeded($protocol);
        }
    }

    private static function commandDeadlineExceeded(string $protocol): MailboxConnectionException
    {
        return new MailboxConnectionException(sprintf(
            '%s command deadline exceeded.',
            strtoupper($protocol),
        ));
    }

    /** @param array<string, mixed> $payload */
    private static function dispatch(?EventDispatcher $events, string $event, array $payload): void
    {
        if ($events === null) {
            return;
        }

        try {
            $events->dispatch($event, $payload);
        } catch (Throwable) {
            // Observability must never affect mailbox protocol outcomes.
        }
    }

    /**
     * @param resource $connection
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     */
    private static function prepareWrite(
        mixed $connection,
        string $protocol,
        ?StreamWaiter $streamWaiter,
        ?CancellationSignal $cancellation,
        ?OperationDeadline $deadline,
    ): void {
        self::assertWriteAllowed($protocol, $cancellation, $deadline);

        if ($streamWaiter !== null) {
            if (!$streamWaiter->waitWritable($connection, $deadline)) {
                throw self::readinessFailure($protocol, 'write', $cancellation, $deadline);
            }

            return;
        }

        if ($deadline !== null) {
            self::applyCommandTimeout($connection, $deadline, $protocol, 'write');
        }
    }

    /**
     * @param resource $connection
     *
     * @throws MailboxConnectionException
     */
    private static function readBlockingLine(mixed $connection, string $protocol, int $maxLength): string
    {
        $line = fgets($connection, max(1, $maxLength));
        if ($line === false) {
            /** @var array<string, mixed> $meta */
            $meta = stream_get_meta_data($connection);
            if (($meta['timed_out'] ?? false) === true) {
                throw new MailboxConnectionException(sprintf('%s server response timed out.', strtoupper($protocol)));
            }

            throw new MailboxConnectionException(sprintf('Failed to read from %s socket.', strtoupper($protocol)));
        }

        if (!str_ends_with($line, "\n") && !feof($connection)) {
            throw new MailboxConnectionException(sprintf(
                '%s response line exceeds %d bytes.',
                strtoupper($protocol),
                $maxLength - 1,
            ));
        }

        return $line;
    }

    /**
     * @param resource $connection
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     */
    private static function readCooperativeLine(
        mixed $connection,
        string $protocol,
        int $maxLength,
        StreamWaiter $streamWaiter,
        ?CancellationSignal $cancellation,
        ?OperationDeadline $deadline,
    ): string {
        $line = '';
        $maxBytes = max(1, $maxLength - 1);

        while (strlen($line) < $maxBytes) {
            if (!$streamWaiter->waitReadable($connection, $deadline)) {
                throw self::readinessFailure($protocol, 'read', $cancellation, $deadline);
            }

            $chunk = fgets($connection, max(2, $maxLength - strlen($line)));
            if ($chunk === false) {
                if (feof($connection)) {
                    throw new MailboxConnectionException(sprintf(
                        'Failed to read from %s socket.',
                        strtoupper($protocol),
                    ));
                }

                continue;
            }

            $line .= $chunk;
            if (str_ends_with($line, "\n") || feof($connection)) {
                return $line;
            }
        }

        throw new MailboxConnectionException(sprintf(
            '%s response line exceeds %d bytes.',
            strtoupper($protocol),
            $maxBytes,
        ));
    }

    private static function readinessFailure(
        string $protocol,
        string $operation,
        ?CancellationSignal $cancellation,
        ?OperationDeadline $deadline,
    ): MailboxConnectionException {
        if ($cancellation?->isRequested() === true) {
            return new MailboxConnectionException(sprintf('%s operation cancelled.', strtoupper($protocol)));
        }
        if ($deadline?->expired() === true) {
            return self::commandDeadlineExceeded($protocol);
        }

        return new MailboxConnectionException(sprintf(
            '%s cooperative %s wait was interrupted.',
            strtoupper($protocol),
            $operation,
        ));
    }

    /**
     * @param resource $connection
     */
    private static function writeFailure(
        mixed $connection,
        string $protocol,
        ?OperationDeadline $deadline,
    ): MailboxConnectionException {
        /** @var array<string, mixed> $metadata */
        $metadata = stream_get_meta_data($connection);
        if ($deadline !== null && ($metadata['timed_out'] ?? false) === true) {
            return self::commandDeadlineExceeded($protocol);
        }

        return new MailboxConnectionException(sprintf(
            'Failed writing to %s socket.',
            strtoupper($protocol),
        ));
    }
}
