<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\Receiver;

use FilesystemIterator;
use Infocyph\TalkingBytes\Core\Event\BestEffortEventDispatcher;
use Infocyph\TalkingBytes\Core\Event\EventDispatcher;
use Infocyph\TalkingBytes\Core\Event\NullEventDispatcher;
use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Core\Support\Clock;
use Infocyph\TalkingBytes\Core\Support\OperationDeadline;
use Infocyph\TalkingBytes\Email\Config\SpoolConfig;
use Infocyph\TalkingBytes\Email\Parser\EmailParser;
use Infocyph\TalkingBytes\Email\Parser\RawEmailParser;
use Infocyph\TalkingBytes\Email\ValueObject\ParsedEmail;
use RuntimeException;
use SplFileInfo;

final readonly class SpoolEmailReceiver implements EmailReceiver
{
    private Clock $clock;

    private EventDispatcher $events;

    private EmailParser $parser;

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \Infocyph\TalkingBytes\Email\Exception\EmailParseException
     */
    public function __construct(
        private SpoolConfig $config,
        ?EmailParser $parser = null,
        private bool $deleteAfterRead = false,
        private ?string $moveAfterRead = null,
        private ?string $failedDirectory = null,
        ?EventDispatcher $events = null,
        ?Clock $clock = null,
        private ?CancellationSignal $cancellation = null,
        private ?OperationDeadline $operationDeadline = null,
    ) {
        $this->parser = $parser ?? new RawEmailParser();
        $this->events = new BestEffortEventDispatcher($events ?? new NullEventDispatcher());
        $this->clock = $clock ?? Clock::system();
        $directories = array_filter([
            $this->config->directory,
            $this->config->processingDirectory,
            $this->moveAfterRead,
            $this->failedDirectory,
        ], is_string(...));
        foreach ($directories as $directory) {
            if ($directory !== '') {
                SpoolConfig::assertLocalPath($directory);
            }
        }
        $normalized = array_map(
            static fn(string $path): string => rtrim(str_replace('\\', '/', $path), '/'),
            $directories,
        );
        if (count($normalized) !== count(array_unique($normalized))) {
            throw new \InvalidArgumentException('Spool source, processing, success, and failure directories must be distinct.');
        }
    }

    /**
     * @throws \RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    public function peek(): ?ParsedEmail
    {
        return $this->readNext(consume: false);
    }

    /**
     * @throws \RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function receive(): ?ParsedEmail
    {
        return $this->receiveParsed();
    }

    /**
     * @return list<ParsedEmail>
     *
     * @throws \RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    public function receiveMany(?int $limit = null): array
    {
        $limit ??= $this->config->maxMessages;

        if ($limit < 1) {
            return [];
        }

        $received = [];

        while (count($received) < $limit) {
            $parsed = $this->receiveParsed();
            if ($parsed === null) {
                break;
            }

            $received[] = $parsed;
        }

        return $received;
    }

    /**
     * @throws \RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    public function receiveParsed(): ?ParsedEmail
    {
        return $this->readNext(consume: true);
    }

    /** @throws RuntimeException */
    private function assertExecutionAllowed(): void
    {
        if ($this->cancellation?->isRequested() === true) {
            throw new RuntimeException('Email receive operation cancelled.');
        }

        if ($this->operationDeadline?->expired() === true) {
            throw new RuntimeException('Email receive operation deadline exceeded.');
        }
    }

    private function beginProcessing(string $file, bool $consume): ?string
    {
        if (!$consume) {
            return $file;
        }

        if ($this->config->processingDirectory !== null && $this->config->processingDirectory !== '') {
            try {
                $this->ensureDirectory($this->config->processingDirectory);
                if (!$this->isSameFilesystem($file, $this->config->processingDirectory)) {
                    return null;
                }

                return $this->moveFileToDirectory($file, $this->config->processingDirectory, ensureUnique: true);
            } catch (RuntimeException|\InvalidArgumentException) {
                return null;
            }
        }

        $claim = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(8)) . '.processing';
        if (!$this->tryRename($file, $claim)) {
            return null;
        }

        return $claim;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMetadata(string $originalPath, string $processingPath, bool $consume): array
    {
        $sizeBytes = filesize($processingPath);

        return [
            'source' => 'spool',
            'path' => $originalPath,
            'original_path' => $originalPath,
            'processing_path' => $processingPath,
            'consumed_at' => $consume ? gmdate(DATE_ATOM, (int) floor($this->clock->timestamp())) : null,
            'size_bytes' => $sizeBytes === false ? 0 : $sizeBytes,
        ];
    }

    /** @throws RuntimeException */
    private function deleteFile(string $file, bool $strict): void
    {
        if (!file_exists($file)) {
            return;
        }

        if (!unlink($file) && $strict) {
            throw new RuntimeException(sprintf('Unable to delete file "%s".', $file));
        }
    }

    private function eligibleSpoolFile(SplFileInfo $entry, string $extension, int $now): ?string
    {
        if ($entry->isLink() || !$entry->isFile() || strcasecmp($entry->getExtension(), $extension) !== 0) {
            return null;
        }

        $file = $entry->getPathname();
        $mtime = filemtime($file);
        if ($mtime === false) {
            return null;
        }

        $age = $now - $mtime;
        if ($this->config->olderThanSeconds !== null && $age < $this->config->olderThanSeconds) {
            return null;
        }
        if ($this->config->newerThanSeconds !== null && $age > $this->config->newerThanSeconds) {
            return null;
        }

        return $file;
    }

    /** @throws RuntimeException */
    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create directory: %s', $directory));
        }
    }

    /**
     * @throws RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    private function finalizeRead(string $file, string $sourceFile): void
    {
        if ($this->moveAfterRead !== null && $this->moveAfterRead !== '') {
            $this->moveFileToDirectory(
                $file,
                $this->moveAfterRead,
                ensureUnique: true,
                targetBasename: basename($sourceFile),
            );

            return;
        }

        if ($this->deleteAfterRead) {
            $this->deleteFile($file, strict: true);

            return;
        }

        if ($file !== $sourceFile) {
            SpoolFilePublisher::move($file, dirname($sourceFile), targetBasename: basename($sourceFile));
        }
    }

    /** @throws \InvalidArgumentException */
    private function firstSpoolFile(): ?string
    {
        $directory = rtrim($this->config->directory, '/\\\\');
        if (!is_dir($directory)) {
            return null;
        }

        $extension = ltrim($this->config->extension, '.');
        $now = (int) floor($this->clock->timestamp());
        $candidate = null;
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }

            $file = $this->eligibleSpoolFile($entry, $extension, $now);
            if ($file !== null && ($candidate === null || strcmp($file, $candidate) < 0)) {
                $candidate = $file;
            }
        }

        return $candidate;
    }

    private function isSameFilesystem(string $file, string $directory): bool
    {
        $source = stat($file);
        $target = stat($directory);
        if (!is_array($source) || !is_array($target)) {
            return false;
        }

        return $source['dev'] === $target['dev'];
    }

    /** @throws RuntimeException */
    private function markFailed(string $file, string $reason, string $sourceFile): void
    {
        if ($this->failedDirectory !== null && $this->failedDirectory !== '') {
            try {
                $target = $this->moveFileToDirectory(
                    $file,
                    $this->failedDirectory,
                    ensureUnique: true,
                    targetBasename: basename($sourceFile),
                );
                $errorPath = $target . '.error.txt';
                $safeReason = preg_replace('/[\x00-\x1F\x7F]/', ' ', $reason) ?? 'Spool processing failed.';
                file_put_contents($errorPath, substr($safeReason, 0, 4096), LOCK_EX);
                chmod($errorPath, 0600);
            } catch (\Throwable) {
                // Best effort quarantine.
            }

            return;
        }

        if ($this->deleteAfterRead) {
            $this->deleteFile($file, strict: false);

            return;
        }

        if ($file !== $sourceFile && file_exists($file)) {
            try {
                SpoolFilePublisher::move($file, dirname($sourceFile), targetBasename: basename($sourceFile));
            } catch (RuntimeException|\InvalidArgumentException) {
                // Preserve the claimed file if a replacement was already published.
            }
        }
    }

    /**
     * @throws RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    private function moveFileToDirectory(
        string $file,
        string $directory,
        bool $ensureUnique = false,
        ?string $targetBasename = null,
    ): string {
        return SpoolFilePublisher::move($file, $directory, $ensureUnique, $targetBasename);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function parseFile(string $raw, array $metadata): ParsedEmail
    {
        return $this->parser->parse($raw, $metadata);
    }

    /** @throws RuntimeException */
    private function readFile(string $file, bool $exclusiveLock): string|false
    {
        $maxBytes = $this->config->maxMessageBytes ?? 10_485_760;
        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            $handle = fopen($file, 'rb');
            $pathState = lstat($file);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($handle)) {
            return false;
        }

        $opened = fstat($handle);
        if (!is_array($pathState) || !is_array($opened)
            || ($pathState['mode'] & 0170000) !== 0100000
            || $pathState['ino'] !== $opened['ino']
            || $pathState['dev'] !== $opened['dev']) {
            fclose($handle);

            return false;
        }

        if ($opened['size'] > $maxBytes) {
            fclose($handle);

            throw new RuntimeException(sprintf('Spool email exceeds configured size limit (%d bytes).', $maxBytes));
        }

        $lockMode = $exclusiveLock ? LOCK_EX : LOCK_SH;
        if ($this->config->lockBeforeRead && !flock($handle, $lockMode)) {
            fclose($handle);

            return false;
        }

        $contents = stream_get_contents($handle, $maxBytes + 1);
        if ($this->config->lockBeforeRead) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return is_string($contents) && strlen($contents) <= $maxBytes ? $contents : false;
    }

    /**
     * @throws RuntimeException
     *
     * @throws \InvalidArgumentException
     */
    private function readNext(bool $consume): ?ParsedEmail
    {
        $this->assertExecutionAllowed();
        $sourceFile = $this->firstSpoolFile();
        if ($sourceFile === null) {
            return null;
        }

        $processingFile = $sourceFile;
        $ownsClaim = false;
        $startedAt = $this->clock->monotonic();
        $this->events->dispatch('email.receive.start', [
            'source' => 'spool',
            'consume' => $consume,
        ]);

        try {
            $claimedFile = $this->beginProcessing($sourceFile, $consume);
            if ($claimedFile === null) {
                $this->events->dispatch('email.receive.finish', [
                    'source' => 'spool',
                    'successful' => false,
                    'failure_category' => 'claim_failure',
                    'duration_ms' => (int) round(($this->clock->monotonic() - $startedAt) * 1000.0),
                ]);

                return null;
            }

            $processingFile = $claimedFile;
            $ownsClaim = $consume && $processingFile !== $sourceFile;
            $raw = $this->readFile($processingFile, $consume);
            if ($raw === false) {
                if ($ownsClaim) {
                    $this->markFailed($processingFile, 'Unable to read spool file.', $sourceFile);
                }
                $this->events->dispatch('email.receive.finish', [
                    'source' => 'spool',
                    'successful' => false,
                    'failure_category' => 'read_failure',
                    'duration_ms' => (int) round(($this->clock->monotonic() - $startedAt) * 1000.0),
                ]);

                return null;
            }

            $parsed = $this->parseFile($raw, $this->buildMetadata($sourceFile, $processingFile, $consume));
        } catch (\Throwable $exception) {
            if ($ownsClaim) {
                $this->markFailed($processingFile, $exception->getMessage(), $sourceFile);
            }
            $this->events->dispatch('email.parse.failed', [
                'source' => 'spool',
                'failure_category' => 'parse_failure',
                'exception_class' => $exception::class,
            ]);
            $this->events->dispatch('email.receive.finish', [
                'source' => 'spool',
                'successful' => false,
                'failure_category' => 'parse_failure',
                'exception_class' => $exception::class,
                'duration_ms' => (int) round(($this->clock->monotonic() - $startedAt) * 1000.0),
            ]);

            return null;
        }

        if ($consume) {
            $this->finalizeRead($processingFile, $sourceFile);
        }

        $this->events->dispatch('email.receive.finish', [
            'source' => 'spool',
            'successful' => true,
            'duration_ms' => (int) round(($this->clock->monotonic() - $startedAt) * 1000.0),
        ]);

        return $parsed;
    }

    private function tryRename(string $source, string $target): bool
    {
        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            return rename($source, $target);
        } finally {
            restore_error_handler();
        }
    }
}
