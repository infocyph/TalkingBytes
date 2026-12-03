<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\System;

use Infocyph\TalkingBytes\Email\EmailMessage;

final readonly class RawEmailBuilder
{
    public function __construct(
        private MimeMessageBuilder $mimeMessageBuilder = new MimeMessageBuilder(),
        private EmailHeaderBuilder $headerBuilder = new EmailHeaderBuilder(),
    ) {}

    /**
     * @throws \LogicException
     *
     * @throws \Infocyph\TalkingBytes\Email\Exception\AttachmentException
     *
     * @throws \RuntimeException
     */
    public function build(EmailMessage $message, bool $includeSubject = true): RawEmailMessage
    {
        $message = $message->prepare();
        $mimeMessage = $this->mimeMessageBuilder->build($message);
        $headers = $this->normalizeLineEndings($this->headerBuilder->build($message, $mimeMessage, $includeSubject));
        $body = $this->normalizeLineEndings($mimeMessage->body);
        $raw = $headers . "\r\n\r\n" . $body;

        return new RawEmailMessage($headers, $body, $raw, strlen($raw));
    }

    /**
     * @param callable(string):void $write
     *
     * @throws \LogicException
     * @throws \RuntimeException
     *
     * @throws \Throwable
     */
    public function buildToStream(
        EmailMessage $message,
        callable $write,
        bool $includeSubject = true,
        ?int $maxBytes = null,
    ): int {
        $message = $message->prepare();
        $bodyStream = fopen('php://temp', 'w+b');
        if (!is_resource($bodyStream)) {
            throw new \RuntimeException('Unable to open temporary stream for raw email body.');
        }

        try {
            $headers = $this->writeNormalizedMimeBody($message, $bodyStream, $includeSubject);
        } catch (\Throwable $exception) {
            fclose($bodyStream);

            throw $exception;
        }

        try {
            $sizeBytes = 0;
            $this->writeWithLimit($headers, $write, $sizeBytes, $maxBytes);
            $this->writeWithLimit("\r\n\r\n", $write, $sizeBytes, $maxBytes);

            rewind($bodyStream);
            while (!feof($bodyStream)) {
                $chunk = fread($bodyStream, 8192);
                if ($chunk === false || $chunk === '') {
                    continue;
                }

                $this->writeWithLimit($chunk, $write, $sizeBytes, $maxBytes);
            }

            return $sizeBytes;
        } finally {
            fclose($bodyStream);
        }
    }

    /**
     * @return array{sizeBytes:int,containsNonAscii:bool,messageId:?string}
     *
     * @throws \LogicException
     *
     * @throws \RuntimeException
     *
     * @throws \Throwable
     */
    public function inspect(EmailMessage $message, bool $includeSubject = true): array
    {
        $message = $message->prepare();
        $sizeBytes = 0;
        $containsNonAscii = false;

        $this->buildToStream(
            $message,
            static function (string $chunk) use (&$sizeBytes, &$containsNonAscii): void {
                $sizeBytes += strlen($chunk);

                if (!$containsNonAscii && preg_match('/[^\x00-\x7F]/', $chunk) === 1) {
                    $containsNonAscii = true;
                }
            },
            $includeSubject,
        );

        return [
            'sizeBytes' => $sizeBytes,
            'containsNonAscii' => $containsNonAscii,
            'messageId' => $this->headerBuilder->resolveMessageId($message),
        ];
    }

    private function normalizeLineEndings(string $value): string
    {
        return str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $value));
    }

    /**
     * @param resource $bodyStream
     *
     * @throws \RuntimeException
     *
     * @throws \LogicException
     *
     * @throws \InvalidArgumentException
     */
    private function writeNormalizedMimeBody(EmailMessage $message, mixed $bodyStream, bool $includeSubject): string
    {
        $normalizer = new LineEndingNormalizer();
        $mimeMessage = $this->mimeMessageBuilder->buildToStream(
            $message,
            static function (string $chunk) use ($bodyStream, $normalizer): void {
                $normalized = $normalizer->push($chunk);
                if ($normalized === '') {
                    return;
                }

                $written = fwrite($bodyStream, $normalized);
                if ($written === false || $written !== strlen($normalized)) {
                    throw new \RuntimeException('Unable to write temporary raw email body chunk.');
                }
            },
        );

        $finalChunk = $normalizer->finish();
        if ($finalChunk !== '') {
            $written = fwrite($bodyStream, $finalChunk);
            if ($written === false || $written !== strlen($finalChunk)) {
                throw new \RuntimeException('Unable to finish raw email line normalization.');
            }
        }

        return $this->normalizeLineEndings($this->headerBuilder->build($message, $mimeMessage, $includeSubject));
    }

    /**
     * @param callable(string):void $write
     *
     * @throws \RuntimeException
     */
    private function writeWithLimit(string $chunk, callable $write, int &$sizeBytes, ?int $maxBytes): void
    {
        if ($chunk === '') {
            return;
        }

        $nextSize = $sizeBytes + strlen($chunk);
        if ($maxBytes !== null && $nextSize > $maxBytes) {
            throw new \RuntimeException(sprintf(
                'Raw email size exceeds configured limit (%d bytes).',
                $maxBytes,
            ));
        }

        $write($chunk);
        $sizeBytes = $nextSize;
    }
}
