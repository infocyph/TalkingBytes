<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\Mailbox;

use Infocyph\TalkingBytes\Core\Event\EventDispatcher;
use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Core\Support\Clock;
use Infocyph\TalkingBytes\Core\Support\OperationDeadline;
use Infocyph\TalkingBytes\Core\Support\Sleeper;
use Infocyph\TalkingBytes\Core\Support\StreamWaiter;
use Infocyph\TalkingBytes\Email\Config\ImapConfig;
use Infocyph\TalkingBytes\Email\Parser\EmailParser;
use Infocyph\TalkingBytes\Email\Parser\RawEmailParser;

final readonly class Mailbox
{
    private EmailParser $parser;

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \Infocyph\TalkingBytes\Email\Exception\EmailParseException
     */
    public function __construct(
        private MailboxTransport $transport,
        ?EmailParser $parser = null,
    ) {
        $this->parser = $parser ?? new RawEmailParser();
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \Infocyph\TalkingBytes\Email\Exception\EmailParseException
     */
    public static function usingImap(
        ImapConfig $config,
        ?EventDispatcher $events = null,
        ?Clock $clock = null,
        ?Sleeper $sleeper = null,
        ?CancellationSignal $cancellation = null,
        ?OperationDeadline $operationDeadline = null,
        ?StreamWaiter $streamWaiter = null,
    ): self {
        return new self(new ImapSocketTransport(
            $config,
            events: $events,
            clock: $clock,
            sleeper: $sleeper,
            cancellation: $cancellation,
            operationDeadline: $operationDeadline,
            streamWaiter: $streamWaiter,
        ));
    }

    /** @throws \InvalidArgumentException */
    public function archive(string $sourceFolder, int $uid, ?string $archiveFolder = null): void
    {
        MailboxFolderNameGuard::assertValid($sourceFolder);
        $target = $archiveFolder;

        if ($target === null || trim($target) === '') {
            foreach (['Archive', 'Archives', '[Gmail]/All Mail'] as $candidate) {
                if ($this->folderExists($candidate)) {
                    $target = $candidate;

                    break;
                }
            }
        }

        $target ??= 'Archive';
        MailboxFolderNameGuard::assertValid($target);

        if (!$this->folderExists($target)) {
            $this->createFolder($target);
        }

        $this->transport->move($sourceFolder, $uid, $target);
    }

    /**
     * @param array{archive?:string,trash?:string,all_mail?:string}|null $strategy
     *
     * @throws \InvalidArgumentException
     */
    public function archiveWithProviderStrategy(string $sourceFolder, int $uid, ?array $strategy = null): void
    {
        $strategy ??= [];
        $target = $strategy['archive'] ?? $strategy['all_mail'] ?? null;
        $this->archive($sourceFolder, $uid, $target);
    }

    public function connect(): void
    {
        $this->transport->connect();
    }

    /** @throws \InvalidArgumentException */
    public function createFolder(string $name): void
    {
        MailboxFolderNameGuard::assertValid($name);
        $this->transport->createFolder($name);
    }

    /** @throws \InvalidArgumentException */
    public function deleteFolder(string $name): void
    {
        MailboxFolderNameGuard::assertValid($name);
        $this->transport->deleteFolder($name);
    }

    /** @throws \InvalidArgumentException */
    public function folder(string $name): MailboxFolder
    {
        MailboxFolderNameGuard::assertValid($name);

        return new MailboxFolder($name, $this->transport, $this->parser);
    }

    /**
     * @return list<MailboxFolderInfo>
     */
    public function folderDetails(): array
    {
        return $this->transport->folderDetails();
    }

    /** @throws \InvalidArgumentException */
    public function folderExists(string $name): bool
    {
        MailboxFolderNameGuard::assertValid($name);

        return $this->transport->folderExists($name);
    }

    /**
     * @return list<string>
     */
    public function folders(): array
    {
        return $this->transport->folders();
    }

    public function logout(): void
    {
        $this->transport->logout();
    }

    public function noop(): void
    {
        $this->transport->noop();
    }

    /** @throws \InvalidArgumentException */
    public function renameFolder(string $name, string $targetName): void
    {
        MailboxFolderNameGuard::assertValid($name);
        MailboxFolderNameGuard::assertValid($targetName);
        $this->transport->renameFolder($name, $targetName);
    }

    /** @throws \InvalidArgumentException */
    public function status(string $name): MailboxStatus
    {
        MailboxFolderNameGuard::assertValid($name);

        return $this->transport->status($name);
    }

    /** @throws \InvalidArgumentException */
    public function subscribeFolder(string $name): void
    {
        MailboxFolderNameGuard::assertValid($name);
        $this->transport->subscribeFolder($name);
    }

    public function transport(): MailboxTransport
    {
        return $this->transport;
    }

    /** @throws \InvalidArgumentException */
    public function unsubscribeFolder(string $name): void
    {
        MailboxFolderNameGuard::assertValid($name);
        $this->transport->unsubscribeFolder($name);
    }

    /**
     * @param callable(string):void $onEvent
     * @param null|callable():bool $shouldStop
     *
     * @throws \InvalidArgumentException
     *
     * @throws \RuntimeException
     */
    public function watch(string $folder, callable $onEvent, int $timeoutSeconds = 30, ?callable $shouldStop = null): void
    {
        MailboxFolderNameGuard::assertValid($folder);
        $this->folder($folder)->watch($onEvent, $timeoutSeconds, $shouldStop);
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \RuntimeException
     */
    public function watchUntilCancelled(
        string $folder,
        callable $onEvent,
        CancellationSignal $cancellation,
        int $timeoutSeconds = 30,
    ): void {
        $this->watch(
            $folder,
            $onEvent,
            $timeoutSeconds,
            $cancellation->isRequested(...),
        );
    }
}
