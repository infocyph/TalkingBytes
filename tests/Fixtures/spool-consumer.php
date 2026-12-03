<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Infocyph\TalkingBytes\Email\Config\SpoolConfig;
use Infocyph\TalkingBytes\Email\Parser\EmailParser;
use Infocyph\TalkingBytes\Email\Parser\RawEmailParser;
use Infocyph\TalkingBytes\Email\Receiver\SpoolEmailReceiver;
use Infocyph\TalkingBytes\Email\ValueObject\ParsedEmail;

require_once __DIR__ . '/filesystem.php';

$directory = talkingBytesFixturePath($argv[1] ?? '', 'spool');
$mode = $argv[2] ?? 'consume';
if (!in_array($mode, ['consume', 'hold', 'crash'], true)) {
    throw new InvalidArgumentException('Unknown spool worker mode.');
}
$marker = ($argv[3] ?? '') === '' ? '' : talkingBytesFixturePath($argv[3], 'spool');
$output = talkingBytesFixturePath($argv[4] ?? '', 'spool');
$processing = isset($argv[5]) ? talkingBytesFixturePath($argv[5], 'spool') : null;

$parser = new class($mode, $marker) implements EmailParser
{
    public function __construct(
        private string $mode,
        private string $marker,
    ) {}

    /** @throws \Infocyph\TalkingBytes\Email\Exception\EmailParseException */
    #[\Override]
    public function parse(string $rawEmail, array $metadata = []): ParsedEmail
    {
        if ($this->marker !== '') {
            file_put_contents($this->marker, 'claimed');
        }

        if ($this->mode === 'crash') {
            exit(0);
        }

        if ($this->mode === 'hold') {
            usleep(300_000);
        }

        return (new RawEmailParser())->parse($rawEmail, $metadata);
    }
};

$email = (new SpoolEmailReceiver(
    new SpoolConfig($directory, processingDirectory: $processing, lockBeforeRead: true),
    parser: $parser,
    deleteAfterRead: true,
))->receiveParsed();

file_put_contents($output, json_encode([
    'subject' => $email?->subject,
], JSON_THROW_ON_ERROR));
