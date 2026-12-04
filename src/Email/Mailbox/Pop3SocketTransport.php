<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\Mailbox;

use Infocyph\TalkingBytes\Core\Event\BestEffortEventDispatcher;
use Infocyph\TalkingBytes\Core\Event\EventDispatcher;
use Infocyph\TalkingBytes\Core\Event\NullEventDispatcher;
use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Core\Support\Clock;
use Infocyph\TalkingBytes\Core\Support\OperationDeadline;
use Infocyph\TalkingBytes\Core\Support\Sleeper;
use Infocyph\TalkingBytes\Core\Support\StreamWaiter;
use Infocyph\TalkingBytes\Email\Config\Pop3Config;
use Infocyph\TalkingBytes\Email\Enum\Pop3Security;
use Infocyph\TalkingBytes\Email\Exception\MailboxAuthenticationException;
use Infocyph\TalkingBytes\Email\Exception\MailboxConnectionException;
use Infocyph\TalkingBytes\Email\Exception\MailboxProtocolException;

final class Pop3SocketTransport implements Pop3Transport
{
    private readonly Clock $clock;

    private readonly EventDispatcher $events;

    private readonly Sleeper $sleeper;

    /**
     * @var list<string>
     */
    private array $capabilities = [];

    /**
     * @var resource|null
     */
    private mixed $connection = null;

    public function __construct(
        private readonly Pop3Config $config,
        ?EventDispatcher $events = null,
        ?Clock $clock = null,
        ?Sleeper $sleeper = null,
        private readonly ?CancellationSignal $cancellation = null,
        private readonly ?OperationDeadline $operationDeadline = null,
        private readonly ?StreamWaiter $streamWaiter = null,
    ) {
        $this->events = new BestEffortEventDispatcher($events ?? new NullEventDispatcher());
        $this->clock = $clock ?? Clock::system();
        $this->sleeper = $sleeper ?? Sleeper::system();
    }

    public function __destruct()
    {
        $this->logout();
    }

    /**
     * @return list<string>
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function capabilities(): array
    {
        $this->connect();

        return $this->capabilities;
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function connect(): void
    {
        $this->assertExecutionAllowed();

        if (is_resource($this->connection)) {
            return;
        }
        $this->connection = SocketMailboxRuntime::connect(
            $this->config->host,
            $this->config->port,
            $this->config->timeoutSeconds,
            'POP3',
            $this->config->security === Pop3Security::Ssl,
            $this->streamWaiter,
            $this->commandDeadline(),
        );

        try {
            $greeting = $this->readLine();
            if (!$this->isOkResponse($greeting)) {
                throw new MailboxProtocolException(sprintf('Unexpected POP3 greeting: %s', trim($greeting)));
            }

            $this->refreshCapabilities();
            $this->negotiateStartTls();
            $this->login();
        } catch (\Throwable $exception) {
            $this->closeConnection();

            throw $exception;
        }
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function delete(int $messageNumber): void
    {
        Pop3MessageNumberGuard::assertValid($messageNumber);
        $response = $this->runSingleCommand(sprintf('DELE %d', $messageNumber));
        $this->expectOk($response, 'DELE');
    }

    /**
     * @return array<int, int>
     *
     * @throws MailboxProtocolException
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function list(): array
    {
        $result = [];
        foreach ($this->runMultilineCommand('LIST', 'LIST') as $line) {
            if (preg_match('/^(\d+)\s+(\d+)$/', $line, $matches) !== 1) {
                continue;
            }

            $messageNumber = (int) $matches[1];
            $size = (int) $matches[2];
            if ($messageNumber < 1) {
                continue;
            }

            $result[$messageNumber] = $size;
        }

        ksort($result);

        return $result;
    }

    #[\Override]
    public function logout(): void
    {
        if (!is_resource($this->connection)) {
            return;
        }

        try {
            $this->runSingleCommand('QUIT');
        } catch (\Throwable) {
            // Best effort for shutdown.
        }

        $this->closeConnection();
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function noop(): void
    {
        $response = $this->runSingleCommand('NOOP');
        $this->expectOk($response, 'NOOP');
    }

    /**
     * @throws MailboxProtocolException
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function rawMessage(int $messageNumber): string
    {
        Pop3MessageNumberGuard::assertValid($messageNumber);

        return implode(
            "\r\n",
            $this->runMultilineCommand(sprintf('RETR %d', $messageNumber), 'RETR'),
        );
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function reset(): void
    {
        $response = $this->runSingleCommand('RSET');
        $this->expectOk($response, 'RSET');
    }

    /**
     * @return list<int>
     *
     * @throws MailboxProtocolException
     *
     * @throws \Infocyph\TalkingBytes\Email\Exception\MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function search(MailboxSearch $search): array
    {
        $criteria = strtoupper($search->toCriteriaString());
        if ($criteria !== 'ALL') {
            throw new MailboxProtocolException('POP3 search only supports ALL criteria.');
        }
        $items = $this->list();

        $uids = [];
        foreach ($items as $messageNumber => $_size) {
            $uids[] = $messageNumber;
        }

        sort($uids);

        if ($search->limit !== null) {
            return array_slice($uids, 0, $search->limit);
        }

        return $uids;
    }

    /**
     * @throws MailboxProtocolException
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function status(): MailboxStatus
    {
        $response = $this->runSingleCommand('STAT');
        $this->expectOk($response, 'STAT');

        if (preg_match('/^\+OK\s+(\d+)\s+\d+/i', $response, $matches) !== 1) {
            throw new MailboxProtocolException(sprintf('Unexpected POP3 STAT response: %s', trim($response)));
        }

        $messages = (int) $matches[1];

        return new MailboxStatus($messages, 0, 0);
    }

    /**
     * @return array<int, string>
     *
     * @throws MailboxProtocolException
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function uidl(): array
    {
        if (!$this->hasCapability('UIDL')) {
            return [];
        }

        $result = [];
        foreach ($this->runMultilineCommand('UIDL', 'UIDL') as $line) {
            if (preg_match('/^(\d+)\s+(\S+)$/', $line, $matches) !== 1) {
                continue;
            }

            $messageNumber = (int) $matches[1];
            if ($messageNumber < 1) {
                continue;
            }

            $result[$messageNumber] = $matches[2];
        }

        ksort($result);

        return $result;
    }

    /**
     * @param callable(string):void $onEvent
     * @param null|callable():bool $shouldStop
     *
     * @throws MailboxProtocolException
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    #[\Override]
    public function watch(callable $onEvent, int $timeoutSeconds = 30, ?callable $shouldStop = null): void
    {
        $stop = $shouldStop ?? static fn(): bool => false;
        $deadline = $this->clock->monotonic() + (float) max(1, $timeoutSeconds);

        while ($this->clock->monotonic() < $deadline && !$stop() && !$this->executionStopRequested()) {
            $status = $this->status();
            $onEvent(sprintf('+OK %d messages', $status->messages));
            $this->sleeper->milliseconds(250);
        }
    }

    /**
     * @param resource $connection
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     */
    private function applyReadDeadline(mixed $connection, OperationDeadline $deadline): void
    {
        $remainingMicros = $deadline->remainingMicroseconds();
        if ($remainingMicros === 0) {
            throw new MailboxConnectionException('POP3 command deadline exceeded.');
        }

        stream_set_timeout(
            $connection,
            intdiv($remainingMicros, 1_000_000),
            $remainingMicros % 1_000_000,
        );
    }

    /** @throws MailboxConnectionException */
    private function assertExecutionAllowed(): void
    {
        if ($this->cancellation?->isRequested() === true) {
            throw new MailboxConnectionException('POP3 operation cancelled.');
        }

        if ($this->operationDeadline?->expired() === true) {
            throw new MailboxConnectionException('POP3 operation deadline exceeded.');
        }
    }

    private function closeConnection(): void
    {
        $connection = $this->connection;
        $this->connection = null;
        if (is_resource($connection)) {
            fclose($connection);
        }

        $this->capabilities = [];
    }

    /** @throws \InvalidArgumentException */
    private function commandDeadline(): OperationDeadline
    {
        $deadline = OperationDeadline::after((float) $this->config->timeoutSeconds, $this->clock);

        return $this->operationDeadline?->earliest($deadline) ?? $deadline;
    }

    /** @phpstan-impure */
    private function executionStopRequested(): bool
    {
        return $this->cancellation?->isRequested() === true
            || $this->operationDeadline?->expired() === true;
    }

    /**
     * @template T of \Throwable
     *
     * @param class-string<T> $exceptionClass
     */
    private function expectOk(string $response, string $stage, string $exceptionClass = MailboxProtocolException::class): void
    {
        if ($this->isOkResponse($response)) {
            return;
        }

        throw new $exceptionClass(sprintf('POP3 %s failed: %s', $stage, trim($response)));
    }

    private function hasCapability(string $name): bool
    {
        return in_array(strtoupper($name), $this->capabilities, true);
    }

    private function isOkResponse(string $response): bool
    {
        return str_starts_with(strtoupper($response), '+OK');
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function login(): void
    {
        foreach ([
            'USER' => $this->config->username,
            'PASS' => $this->config->password,
        ] as $verb => $value) {
            $response = $this->runSingleCommand(sprintf('%s %s', $verb, $value));
            $this->expectOk($response, $verb, MailboxAuthenticationException::class);
        }
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws MailboxProtocolException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function negotiateStartTls(): void
    {
        $mustUseTls = match ($this->config->security) {
            Pop3Security::StartTlsRequired => true,
            Pop3Security::StartTlsOptional => true,
            default => null,
        };
        if ($mustUseTls === null) {
            return;
        }

        if (!SocketMailboxRuntime::shouldStartTls($mustUseTls, $this->hasCapability('STLS'), 'pop3')) {
            return;
        }

        $response = $this->runSingleCommand('STLS');
        $this->expectOk($response, 'STLS', MailboxConnectionException::class);

        SocketMailboxRuntime::enableTls(
            $this->requireConnection(),
            'pop3',
            $this->streamWaiter,
            $this->commandDeadline(),
        );

        $this->refreshCapabilities();
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function readLine(): string
    {
        return $this->readLineUntil($this->commandDeadline());
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function readLineUntil(OperationDeadline $deadline): string
    {
        $this->assertExecutionAllowed();
        $connection = $this->requireConnection();
        $this->applyReadDeadline($connection, $deadline);
        $line = SocketMailboxRuntime::readLine(
            $connection,
            'pop3',
            streamWaiter: $this->streamWaiter,
            cancellation: $this->cancellation,
            deadline: $deadline,
        );
        $this->assertExecutionAllowed();
        if ($deadline->expired()) {
            throw new MailboxConnectionException('POP3 command deadline exceeded.');
        }

        return $line;
    }

    /**
     * @return list<string>
     *
     * @throws MailboxProtocolException
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function readMultilineResponse(?OperationDeadline $deadline = null): array
    {
        $deadline ??= $this->commandDeadline();
        $lines = [];
        $bytes = 0;

        try {
            while (true) {
                $line = $this->readLineUntil($deadline);
                $trimmed = rtrim($line, "\r\n");

                if ($trimmed === '.') {
                    break;
                }

                if (str_starts_with($trimmed, '..')) {
                    $trimmed = substr($trimmed, 1);
                }

                $lines[] = $trimmed;
                $bytes += strlen($line);
                if (count($lines) > $this->config->maxResponseLines || $bytes > $this->config->maxResponseBytes) {
                    throw new MailboxProtocolException('POP3 multiline response exceeds configured bounds.');
                }
            }

            return $lines;
        } finally {
            $this->restoreReadTimeout();
        }
    }

    /**
     * @throws MailboxConnectionException
     * @throws MailboxProtocolException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function refreshCapabilities(): void
    {
        $deadline = $this->commandDeadline();

        try {
            $this->write("CAPA\r\n");
            $status = $this->readLineUntil($deadline);

            if (!$this->isOkResponse($status)) {
                $this->capabilities = [];

                return;
            }

            $capabilities = [];
            foreach ($this->readMultilineResponse($deadline) as $line) {
                $parts = preg_split('/\s+/', trim($line)) ?: [];
                if ($parts === []) {
                    continue;
                }

                $capabilities[] = strtoupper($parts[0]);
            }

            $this->capabilities = $capabilities;
        } finally {
            $this->restoreReadTimeout();
        }
    }

    /**
     * @return resource
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function requireConnection()
    {
        if (!is_resource($this->connection)) {
            $this->connect();
        }

        if (!is_resource($this->connection)) {
            throw new MailboxConnectionException('POP3 connection is not available.');
        }

        return $this->connection;
    }

    private function restoreReadTimeout(): void
    {
        if (is_resource($this->connection)) {
            stream_set_timeout($this->connection, $this->config->timeoutSeconds);
        }
    }

    /**
     * @return list<string>
     *
     * @throws MailboxProtocolException
     *
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function runMultilineCommand(string $command, string $stage): array
    {
        $deadline = $this->commandDeadline();

        try {
            $status = $this->runSingleCommand($command, $deadline);
            $this->expectOk($status, $stage);

            return $this->readMultilineResponse($deadline);
        } finally {
            $this->restoreReadTimeout();
        }
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function runSingleCommand(string $command, ?OperationDeadline $deadline = null): string
    {
        $this->assertExecutionAllowed();
        $start = SocketMailboxRuntime::dispatchStart('pop3', $command, [
            'host' => $this->config->host,
            'port' => $this->config->port,
        ], $this->events, $this->clock);
        $this->write($command . "\r\n");
        $response = $deadline === null ? $this->readLine() : $this->readLineUntil($deadline);
        SocketMailboxRuntime::dispatchFinish(
            'pop3',
            $start['command'],
            trim($response),
            $start['duration_ms'],
            ['host' => $this->config->host, 'port' => $this->config->port],
            $this->events,
            $this->clock,
        );

        return $response;
    }

    /**
     * @throws MailboxConnectionException
     *
     * @throws \InvalidArgumentException
     *
     * @throws \Throwable
     */
    private function write(string $value): void
    {
        $this->assertExecutionAllowed();
        $deadline = $this->commandDeadline();
        SocketMailboxRuntime::write(
            $this->requireConnection(),
            $value,
            'pop3',
            $this->streamWaiter,
            $this->cancellation,
            $deadline,
        );
        $this->assertExecutionAllowed();
        if ($deadline->expired()) {
            throw new MailboxConnectionException('POP3 command deadline exceeded.');
        }
    }
}
