<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\System;

use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Core\Support\OperationDeadline;
use Infocyph\TalkingBytes\Core\Support\StreamWaiter;
use RuntimeException;

final readonly class SmtpIoRuntime
{
    public function __construct(
        private ?CancellationSignal $cancellation = null,
        private ?OperationDeadline $operationDeadline = null,
        private ?StreamWaiter $streamWaiter = null,
    ) {}

    /** @throws RuntimeException */
    public function assertExecutionAllowed(?OperationDeadline $deadline = null): void
    {
        if ($this->cancellation?->isRequested() === true) {
            throw new RuntimeException('SMTP operation cancelled.');
        }
        if ($this->operationDeadline?->expired() === true) {
            throw new RuntimeException('SMTP operation deadline exceeded.');
        }
        if ($deadline?->expired() === true) {
            throw new RuntimeException('SMTP command deadline exceeded.');
        }
    }

    /**
     * @param resource $connection
     *
     * @throws RuntimeException
     */
    public function readLine(mixed $connection, OperationDeadline $deadline): string
    {
        $this->assertExecutionAllowed($deadline);

        if ($this->streamWaiter === null) {
            return $this->readBlockingLine($connection, $deadline);
        }

        return $this->readCooperativeLine($connection, $deadline);
    }

    /**
     * @param resource $connection
     *
     * @throws RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    public function write(mixed $connection, string $data, OperationDeadline $deadline): void
    {
        $dataLength = strlen($data);
        $bytesWritten = 0;

        while ($bytesWritten < $dataLength) {
            $this->assertExecutionAllowed($deadline);
            $effectiveDeadline = $this->prepareWrite($connection, $deadline);

            set_error_handler(
                static fn(): bool => true,
                E_NOTICE | E_WARNING,
            );

            try {
                $written = fwrite($connection, substr($data, $bytesWritten));
            } finally {
                restore_error_handler();
            }

            if ($written === false || $written === 0) {
                if ($written === 0 && $this->streamWaiter !== null) {
                    continue;
                }

                throw $this->writeFailure($connection, $effectiveDeadline, $deadline);
            }

            $this->assertExecutionAllowed($deadline);
            $bytesWritten += $written;
        }
    }

    /**
     * @param resource $connection
     *
     * @throws RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    private function applyBlockingTimeout(mixed $connection, OperationDeadline $deadline): void
    {
        $remainingMicros = $deadline->remainingMicroseconds();
        if ($remainingMicros === 0) {
            $this->assertExecutionAllowed($deadline);

            throw new RuntimeException('SMTP command deadline exceeded.');
        }

        if (!stream_set_timeout(
            $connection,
            intdiv($remainingMicros, 1_000_000),
            $remainingMicros % 1_000_000,
        )) {
            throw new RuntimeException('Unable to bound SMTP socket write by the operation deadline.');
        }
    }

    /**
     * @param resource $connection
     *
     * @throws RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    private function prepareWrite(mixed $connection, OperationDeadline $deadline): OperationDeadline
    {
        $effectiveDeadline = $this->operationDeadline?->earliest($deadline) ?? $deadline;
        if ($this->streamWaiter === null) {
            $this->applyBlockingTimeout($connection, $effectiveDeadline);

            return $effectiveDeadline;
        }

        if (!$this->streamWaiter->waitWritable($connection, $effectiveDeadline)) {
            $this->assertExecutionAllowed($deadline);

            throw new RuntimeException('SMTP cooperative write wait was interrupted.');
        }

        return $effectiveDeadline;
    }

    /**
     * @param resource $connection
     *
     * @throws RuntimeException
     */
    private function readBlockingLine(mixed $connection, OperationDeadline $deadline): string
    {
        $line = fgets($connection, 1024);
        if ($line === false) {
            /** @var array<string, mixed> $metadata */
            $metadata = stream_get_meta_data($connection);
            if (($metadata['timed_out'] ?? false) === true) {
                throw new RuntimeException('SMTP server response timed out.');
            }

            $this->assertExecutionAllowed($deadline);

            throw new RuntimeException('Failed to read SMTP server response.');
        }

        $this->assertExecutionAllowed($deadline);

        return $line;
    }

    /**
     * @param resource $connection
     *
     * @throws RuntimeException
     */
    private function readCooperativeLine(mixed $connection, OperationDeadline $deadline): string
    {
        $line = '';

        while (strlen($line) < 1023) {
            if (!$this->streamWaiter?->waitReadable($connection, $deadline)) {
                $this->assertExecutionAllowed($deadline);

                throw new RuntimeException('SMTP cooperative read wait was interrupted.');
            }

            $chunk = fgets($connection, max(2, 1024 - strlen($line)));
            $this->assertExecutionAllowed($deadline);
            if ($chunk === false) {
                if (feof($connection)) {
                    throw new RuntimeException('Failed to read SMTP server response.');
                }

                continue;
            }

            $line .= $chunk;
            if (str_ends_with($line, "\n") || feof($connection)) {
                return $line;
            }
        }

        throw new RuntimeException('SMTP response line exceeds 1023 bytes.');
    }

    /**
     * @param resource $connection
     *
     * @throws RuntimeException
     */
    private function writeFailure(
        mixed $connection,
        OperationDeadline $effectiveDeadline,
        OperationDeadline $commandDeadline,
    ): RuntimeException {
        /** @var array<string, mixed> $metadata */
        $metadata = stream_get_meta_data($connection);
        if (($metadata['timed_out'] ?? false) === true) {
            if ($this->operationDeadline !== null && $effectiveDeadline === $this->operationDeadline) {
                return new RuntimeException('SMTP operation deadline exceeded.');
            }

            return new RuntimeException('SMTP command deadline exceeded.');
        }

        $this->assertExecutionAllowed($commandDeadline);

        return new RuntimeException('Failed to write to SMTP server socket.');
    }
}
