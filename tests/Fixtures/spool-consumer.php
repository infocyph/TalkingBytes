<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Infocyph\TalkingBytes\Email\Config\SpoolConfig;
use Infocyph\TalkingBytes\Email\Parser\EmailParser;
use Infocyph\TalkingBytes\Email\Parser\RawEmailParser;
use Infocyph\TalkingBytes\Email\Receiver\SpoolEmailReceiver;
use Infocyph\TalkingBytes\Email\ValueObject\ParsedEmail;

require_once __DIR__ . '/filesystem.php';

$mode = match ($argv[1] ?? '') {
    'consume' => 'consume',
    'hold' => 'hold',
    'crash' => 'crash',
    default => throw new InvalidArgumentException('Unknown spool worker mode.'),
};
$family = match ($argv[2] ?? '') {
    'legacy' => 'spool-legacy',
    'workers' => 'spool',
    default => throw new InvalidArgumentException('Unknown spool worker family.'),
};
$filename = match ($argv[3] ?? '') {
    'first.json' => 'first.json',
    'second.json' => 'second.json',
    'crash.json' => 'crash.json',
    'hold-first.json' => 'hold-first.json',
    'hold-second.json' => 'hold-second.json',
    'crash-first.json' => 'crash-first.json',
    'crash-second.json' => 'crash-second.json',
    default => throw new InvalidArgumentException('Unknown spool worker output.'),
};
$output = talkingBytesFixturePath($filename, $family);
$directory = $family === 'spool' ? talkingBytesFixturePath('inbox', $family) : dirname($output);
$processing = $family === 'spool' ? talkingBytesFixturePath('processing', $family) : null;
$marker = match (true) {
    $mode === 'consume' => '',
    $family === 'spool-legacy' => talkingBytesFixturePath('claimed', $family),
    $mode === 'hold' => talkingBytesFixturePath('hold.marker', $family),
    default => talkingBytesFixturePath('crash.marker', $family),
};

$parser = new class($mode, $marker) implements EmailParser
{
    public function __construct(
        private string $mode,
        private string $marker,
    ) {}

    /**
     * @throws \Infocyph\TalkingBytes\Email\Exception\EmailParseException
     *
     * @throws \InvalidArgumentException
     */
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
