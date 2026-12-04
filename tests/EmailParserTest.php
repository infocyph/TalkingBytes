<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Email\Config\SpoolConfig;
use Infocyph\TalkingBytes\Email\Exception\EmailParseException;
use Infocyph\TalkingBytes\Email\Parser\EmailParser;
use Infocyph\TalkingBytes\Email\Parser\HeaderParser;
use Infocyph\TalkingBytes\Email\Parser\RawEmailParser;
use Infocyph\TalkingBytes\Email\Receiver\SpoolEmailReceiver;
use Infocyph\TalkingBytes\Email\ValueObject\InMemoryAttachmentContentResolver;
use Infocyph\TalkingBytes\Email\ValueObject\ParsedEmail;
use Infocyph\TalkingBytes\Email\ValueObject\ParsedEmailPart;
use Infocyph\TalkingBytes\Email\ValueObject\ReceivedAttachment;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Fixtures/filesystem.php';

it('parses MIME headers when optional charset functions are unavailable', function (string $disabled): void {
    $script = <<<'PHP'
require $argv[1] . '/vendor/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader();
$loader->addPsr4('Infocyph\\TalkingBytes\\', $argv[1] . '/src');
$loader->register();
$parser = new Infocyph\TalkingBytes\Email\Parser\HeaderParser();
$headers = $parser->parse(implode("\r\n", [
    'Subject: plain ASCII',
    'X-Base64: =?UTF-8?B?VGVzdCDDpA==?=',
    'X-Quoted: =?UTF-8?Q?hello_=C3=A4?=',
    'X-Adjacent: =?UTF-8?B?VGVzdA==?= =?UTF-8?B?IMOk?=',
    'X-Legacy: =?ISO-8859-1?Q?caf=E9?=',
]));
echo json_encode([
    $headers->first('Subject'),
    $headers->first('X-Base64'),
    $headers->first('X-Quoted'),
    $headers->first('X-Adjacent'),
    bin2hex((string) $headers->first('X-Legacy')),
], JSON_THROW_ON_ERROR);
PHP;
    $process = proc_open(
        [PHP_BINARY, '-d', 'disable_functions=' . $disabled, '-r', $script, dirname(__DIR__)],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    Assert::assertIsResource($process);

    try {
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
    } finally {
        foreach ([$pipes[1], $pipes[2]] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $exitCode = proc_close($process);
    }

    expect($error)->toBe('')
        ->and($exitCode)->toBe(0)
        ->and(json_decode((string) $output, true, flags: JSON_THROW_ON_ERROR))->toBe([
            'plain ASCII', 'Test ä', 'hello ä', 'Test ä',
            str_contains($disabled, 'mb_convert_encoding') ? '636166e9' : '636166c3a9',
        ]);
})->with([
    'iconv absent' => ['iconv_mime_decode,iconv'],
    'iconv and mbstring absent' => ['iconv_mime_decode,iconv,mb_convert_encoding'],
]);

it('parses folded and duplicate headers', function (): void {
    $raw = implode("\r\n", [
        'From: "Sender Name" <sender@example.com>',
        'To: alice@example.com, Bob <bob@example.com>',
        'Subject: =?UTF-8?B?VGVzdCDDpA==?=',
        'Received: by mx1.example.net',
        'Received: by mx2.example.net',
        'X-Trace: one',
        "\tcontinued",
        '',
        'Body',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    expect($parsed->subject)->toBe('Test ä');
    expect($parsed->headers['received'] ?? [])->toHaveCount(2);
    expect($parsed->headers['x-trace'][0] ?? null)->toBe('one continued');
    expect($parsed->from->count())->toBe(1);
    expect($parsed->to->count())->toBe(2);
});

it('preserves duplicate Authentication-Results headers', function (): void {
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: alice@example.com',
        'Subject: Auth headers',
        'Authentication-Results: mx1.example.com; dkim=pass header.d=example.com',
        'Authentication-Results: mx2.example.com; spf=pass smtp.mailfrom=example.com',
        '',
        'Body',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    expect($parsed->headers['authentication-results'] ?? [])->toHaveCount(2);
});

it('preserves binary MIME attachment bytes through every message boundary', function (string $layout, string $eol): void {
    $bytes = "prefix\0\xff\rbare-cr\nbare-lf\r\n--outer-suffix\r\npaired\t suffix\r\n";
    $part = implode($eol, [
        'Content-Type: application/octet-stream',
        'Content-Disposition: attachment; filename=blob.bin',
        'Content-Transfer-Encoding: binary',
        '', '',
    ]) . $bytes;
    $raw = match ($layout) {
        'single' => $part,
        'multipart' => 'Content-Type: multipart/mixed; boundary=outer' . $eol . $eol
            . '--outer' . $eol . $part . $eol . '--outer--' . $eol,
        'nested' => 'Content-Type: multipart/mixed; boundary=outer' . $eol . $eol
            . '--outer' . $eol . 'Content-Type: multipart/mixed; boundary=inner' . $eol . $eol
            . '--inner' . $eol . $part . $eol . '--inner--' . $eol . $eol . '--outer--' . $eol,
        default => throw new InvalidArgumentException('Unknown MIME test layout.'),
    };

    $parsed = (new RawEmailParser())->parse($raw);
    expect($parsed->attachments)->toHaveCount(1)
        ->and($parsed->attachments[0]->contents())->toBe($bytes);
})->with(['single', 'multipart', 'nested'])->with([
    'CRLF framing' => ["\r\n"],
    'LF framing' => ["\n"],
    'CR framing' => ["\r"],
]);

it('parses headerless MIME parts and padded delimiters without consuming their body bytes', function (): void {
    $raw = "Content-Type: multipart/mixed; boundary=frame\r\n\r\n"
        . "preamble\r\n--frame \t\r\n\r\nplain\rbody\nbytes\r\n"
        . "--frame-- \t\r\nepilogue";
    $parsed = (new RawEmailParser())->parse($raw);

    expect($parsed->textBody)->toBe("plain\rbody\nbytes")
        ->and($parsed->parts)->toHaveCount(2);
});

it('parses nested multipart email and extracts attachments', function (): void {
    $boundaryMixed = 'mixed-123';
    $boundaryAlt = 'alt-123';
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: alice@example.com',
        'Subject: Multipart',
        sprintf('Content-Type: multipart/mixed; boundary="%s"', $boundaryMixed),
        '',
        sprintf('--%s', $boundaryMixed),
        sprintf('Content-Type: multipart/alternative; boundary="%s"', $boundaryAlt),
        '',
        sprintf('--%s', $boundaryAlt),
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: quoted-printable',
        '',
        'Hello=20plain',
        sprintf('--%s', $boundaryAlt),
        'Content-Type: text/html; charset=UTF-8',
        'Content-Transfer-Encoding: quoted-printable',
        '',
        '<p>Hello html</p>',
        sprintf('--%s--', $boundaryAlt),
        sprintf('--%s', $boundaryMixed),
        'Content-Type: application/pdf; name="report.pdf"',
        'Content-Disposition: attachment; filename="report.pdf"',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('PDF-CONTENT'),
        sprintf('--%s--', $boundaryMixed),
        '',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    expect($parsed->textBody)->toBe('Hello plain');
    expect($parsed->htmlBody)->toContain('Hello html');
    expect($parsed->attachments)->toHaveCount(1);
    expect($parsed->attachments[0]->filename)->toBe('report.pdf');
    expect($parsed->attachments[0]->contents())->toBe('PDF-CONTENT');
});

it('assigns stable MIME part numbers for nested multipart structures', function (): void {
    $boundaryMixed = 'mix-root';
    $boundaryRelated = 'rel-1';
    $boundaryAlt = 'alt-1';

    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: alice@example.com',
        'Subject: Part numbers',
        sprintf('Content-Type: multipart/mixed; boundary="%s"', $boundaryMixed),
        '',
        sprintf('--%s', $boundaryMixed),
        sprintf('Content-Type: multipart/related; boundary="%s"', $boundaryRelated),
        '',
        sprintf('--%s', $boundaryRelated),
        sprintf('Content-Type: multipart/alternative; boundary="%s"', $boundaryAlt),
        '',
        sprintf('--%s', $boundaryAlt),
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Plain',
        sprintf('--%s', $boundaryAlt),
        'Content-Type: text/html; charset=UTF-8',
        '',
        '<p>Html</p>',
        sprintf('--%s--', $boundaryAlt),
        sprintf('--%s', $boundaryRelated),
        'Content-Type: image/png; name="logo.png"',
        'Content-Disposition: inline; filename="logo.png"',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('image'),
        sprintf('--%s--', $boundaryRelated),
        sprintf('--%s', $boundaryMixed),
        'Content-Type: application/pdf; name="report.pdf"',
        'Content-Disposition: attachment; filename="report.pdf"',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('pdf'),
        sprintf('--%s--', $boundaryMixed),
        '',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    $partNumbers = [];
    $collect = function (array $parts) use (&$collect, &$partNumbers): void {
        foreach ($parts as $part) {
            Assert::assertInstanceOf(ParsedEmailPart::class, $part);
            if ($part->filename !== null) {
                $partNumbers[] = $part->partNumber;
            }
            if ($part->children !== []) {
                $collect($part->children);
            }
        }
    };
    $collect($parsed->parts);

    expect($partNumbers)->toContain('1.2');
    expect($partNumbers)->toContain('2');
});

it('supports spool receiver peek and receiveMany with parser-backed output', function (): void {
    $directory = __DIR__.'/.tmp-spool-parse-'.bin2hex(random_bytes(4));
    mkdir($directory, 0775, true);

    file_put_contents($directory.'/20260101_000001_a.eml', "From: sender@example.com\r\nTo: a@example.com\r\nSubject: A\r\n\r\nBody A");
    file_put_contents($directory.'/20260101_000002_b.eml', "From: sender@example.com\r\nTo: b@example.com\r\nSubject: B\r\n\r\nBody B");

    $receiver = new SpoolEmailReceiver(new SpoolConfig($directory), deleteAfterRead: true);

    $peeked = $receiver->peek();
    expect($peeked?->subject)->toBe('A');

    $emails = $receiver->receiveMany(2);
    expect($emails)->toHaveCount(2);
    expect($emails[0]->subject)->toBe('A');
    expect($emails[1]->subject)->toBe('B');
    expect(talkingBytesFixtureGlob($directory.'/*.eml'))->toHaveCount(0);

    rmdir($directory);
});

it('moves unreadable spool files to failed directory', function (): void {
    $directory = __DIR__.'/.tmp-spool-failed-'.bin2hex(random_bytes(4));
    $failed = $directory.'/failed';
    mkdir($directory, 0775, true);

    file_put_contents($directory.'/20260101_000001_bad.eml', '');

    $receiver = new SpoolEmailReceiver(
        new SpoolConfig($directory),
        parser: new class implements EmailParser
        {
            /** @throws \RuntimeException */
            #[\Override]
            public function parse(string $rawEmail, array $metadata = []): never
            {
                unset($rawEmail, $metadata);

                throw new RuntimeException('corrupt');
            }
        },
        failedDirectory: $failed,
    );

    $email = $receiver->receiveParsed();

    expect($email)->toBeNull();
    expect(talkingBytesFixtureGlob($failed.'/*.eml'))->toHaveCount(1);
    expect(talkingBytesFixtureGlob($failed.'/*.error.txt'))->toHaveCount(1);

    foreach (talkingBytesFixtureGlob($failed.'/*') as $path) {
        unlink($path);
    }
    rmdir($failed);
    rmdir($directory);
});

it('decodes quoted printable body and converts charset to utf8', function (): void {
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: user@example.com',
        'Subject: Charset',
        'Content-Type: text/plain; charset=ISO-8859-1',
        'Content-Transfer-Encoding: quoted-printable',
        '',
        'Caf=E9',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    expect($parsed->textBody)->toBe('Café');
});

it('parses filename continuation parameters for attachments', function (): void {
    $boundary = 'mix-boundary';
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: user@example.com',
        'Subject: Filename star',
        sprintf('Content-Type: multipart/mixed; boundary="%s"', $boundary),
        '',
        sprintf('--%s', $boundary),
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Body',
        sprintf('--%s', $boundary),
        'Content-Type: application/octet-stream',
        "Content-Disposition: attachment; filename*0*=UTF-8''long-%E2%82%AC;",
        ' filename*1*=report.pdf',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('bytes'),
        sprintf('--%s--', $boundary),
        '',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    expect($parsed->attachments)->toHaveCount(1);
    expect($parsed->attachments[0]->filename)->toBe('long-€report.pdf');
});

it('parses complex address formats and ignores invalid entries', function (): void {
    $raw = implode("\r\n", [
        'From: "Last, First" <sender@example.com>',
        'To: Group: a@example.com, b@example.com;, "=?UTF-8?B?Sm9zw6k=?=" <jose@example.com>, broken-address',
        'Subject: Addresses',
        '',
        'Body',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    expect($parsed->from->count())->toBe(1);
    expect($parsed->to->count())->toBeGreaterThanOrEqual(2);
    expect($parsed->to->all()[0]->email)->not->toBeNull();
});

it('parses group, undisclosed recipients, and comments in address headers', function (): void {
    $raw = implode("\r\n", [
        'From: "Sender, Team" <sender@example.com>',
        'To: undisclosed-recipients:;, Group: "A, User" <a@example.com>, b@example.com; (comment)',
        'Cc: John Doe (Billing) <john@example.com>',
        'Subject: Address edge',
        '',
        'Body',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    expect($parsed->to->count())->toBeGreaterThanOrEqual(2);
    expect(array_any(
        $parsed->to->all(),
        static fn ($addr): bool => $addr->email === 'a@example.com',
    ))->toBeTrue();
    expect(array_any(
        $parsed->to->all(),
        static fn ($addr): bool => $addr->email === 'b@example.com',
    ))->toBeTrue();
    expect($parsed->cc->first()?->email)->toBe('john@example.com');
});

it('handles multipart preamble and epilogue safely', function (): void {
    $boundary = 'safe-b';
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: user@example.com',
        'Subject: Preamble',
        sprintf('Content-Type: multipart/alternative; boundary="%s"', $boundary),
        '',
        'This is preamble text',
        sprintf('--%s', $boundary),
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Plain body',
        sprintf('--%s', $boundary),
        'Content-Type: text/html; charset=UTF-8',
        '',
        '<p>Html body</p>',
        sprintf('--%s--', $boundary),
        'This is epilogue text',
        '',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    expect($parsed->textBody)->toBe('Plain body');
    expect($parsed->htmlBody)->toContain('Html body');
});

it('exposes parsed email convenience helpers', function (): void {
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: user@example.com',
        'Subject: Mail delivery failed',
        'In-Reply-To: <abc@example.com>',
        '',
        'Body',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);

    expect($parsed->fromEmail())->toBe('sender@example.com');
    expect($parsed->subjectOrEmpty())->toBe('Mail delivery failed');
    expect($parsed->isReply())->toBeTrue();
    expect($parsed->isBounceCandidate())->toBeTrue();
    expect($parsed->headers('to'))->toHaveCount(1);
});

it('exposes received attachment helper methods', function (): void {
    $boundary = 'mix-img';
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: user@example.com',
        'Subject: Attach',
        sprintf('Content-Type: multipart/mixed; boundary="%s"', $boundary),
        '',
        sprintf('--%s', $boundary),
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Body',
        sprintf('--%s', $boundary),
        'Content-Type: image/png',
        'Content-Disposition: inline; filename="logo bad @2x.png"',
        'Content-ID: <logo>',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('png-bytes'),
        sprintf('--%s--', $boundary),
        '',
    ]);

    $parsed = (new RawEmailParser)->parse($raw);
    $attachment = $parsed->firstAttachment();

    expect($parsed->hasAttachments())->toBeTrue();
    expect($parsed->attachmentCount())->toBe(1);
    Assert::assertNotNull($attachment);
    expect($attachment->extension())->toBe('png');
    expect($attachment->isImage())->toBeTrue();
    expect($attachment->isInline())->toBeTrue();
    expect($attachment->safeFilename())->toBe('logo_bad__2x.png');
    expect($attachment->contentHash())->toBe(hash('sha256', 'png-bytes'));
});

it('normalizes unsafe attachment filenames for filesystem use', function (): void {
    $boundary = 'mix-safe-name';
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: user@example.com',
        'Subject: Unsafe name',
        sprintf('Content-Type: multipart/mixed; boundary="%s"', $boundary),
        '',
        sprintf('--%s', $boundary),
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Body',
        sprintf('--%s', $boundary),
        'Content-Type: application/octet-stream',
        'Content-Disposition: attachment; filename="../etc/passwd"',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('secret-bytes'),
        sprintf('--%s--', $boundary),
    ]);

    $parsed = (new RawEmailParser)->parse($raw);
    $attachment = $parsed->firstAttachment();

    Assert::assertNotNull($attachment);
    expect($attachment->safeFilename())->toBe('passwd');
});

it('sanitizes unsafe attachment filenames with control and traversal characters', function (): void {
    $attachment = new ReceivedAttachment(
        filename: "../bad\r\n\0name.txt",
        mimeType: 'application/octet-stream',
        sizeBytes: 5,
        contentId: null,
        inline: false,
        contentResolver: new InMemoryAttachmentContentResolver('bytes'),
    );

    expect($attachment->safeFilename())->toStartWith('bad');
    expect($attachment->safeFilename())->toEndWith('name.txt');
    expect($attachment->safeFilename())->not->toContain('/');
});

it('supports processing directory flow and metadata on spool receive', function (): void {
    $baseDirectory = __DIR__.'/.tmp-spool-processing-'.bin2hex(random_bytes(4));
    $processingDirectory = $baseDirectory.'/processing';
    $processedDirectory = $baseDirectory.'/processed';
    mkdir($baseDirectory, 0775, true);

    file_put_contents($baseDirectory.'/20260101_000001_a.eml', "From: sender@example.com\r\nTo: a@example.com\r\nSubject: A\r\n\r\nBody A");

    $receiver = new SpoolEmailReceiver(
        new SpoolConfig($baseDirectory, processingDirectory: $processingDirectory),
        deleteAfterRead: false,
        moveAfterRead: $processedDirectory,
    );

    $email = $receiver->receiveParsed();

    Assert::assertNotNull($email);
    expect($email->metadata['source'] ?? null)->toBe('spool');
    expect($email->metadata['original_path'] ?? null)->toContain('.eml');
    expect($email->metadata['processing_path'] ?? null)->toContain('/processing/');
    expect(talkingBytesFixtureGlob($baseDirectory.'/*.eml'))->toHaveCount(0);
    expect(talkingBytesFixtureGlob($processingDirectory.'/*.eml'))->toHaveCount(0);
    expect(talkingBytesFixtureGlob($processedDirectory.'/*.eml'))->toHaveCount(1);

    foreach (talkingBytesFixtureGlob($processedDirectory.'/*') as $path) {
        unlink($path);
    }
    rmdir($processedDirectory);
    rmdir($processingDirectory);
    rmdir($baseDirectory);
});

it('supports strict and tolerant header parsing modes', function (): void {
    $headerBlock = implode("\r\n", [
        ' malformed-leading-fold',
        'Subject: Hello',
        'X-Test Broken',
    ]);

    $tolerant = (new HeaderParser(HeaderParser::MODE_TOLERANT))->parse($headerBlock);

    expect($tolerant->first('Subject'))->toBe('Hello');
    expect($tolerant->asMap()['x-invalid-header'] ?? [])->toHaveCount(2);

    expect(fn () => (new HeaderParser(HeaderParser::MODE_STRICT))->parse($headerBlock))
        ->toThrow(EmailParseException::class);
});

it('handles long and multi-encoded header values', function (): void {
    $longSegment = str_repeat('x', 240);
    $headerBlock = implode("\r\n", [
        'Subject: =?UTF-8?Q?Hello?= plain =?UTF-8?Q?_World?=',
        'X-Long: '.$longSegment,
        '',
    ]);

    $parsed = (new HeaderParser)->parse($headerBlock);

    expect($parsed->first('subject'))->toBe('Hello plain  World');
    expect($parsed->first('x-long'))->toBe($longSegment);
});

it('decodes mixed and fallback encoded words in header values', function (): void {
    $headerBlock = "Subject: Hello =?UTF-8?Q?Jos=C3=A9?= =?UTF-8?Q?World?=\r\n";

    $parsed = (new HeaderParser)->parse($headerBlock);

    expect($parsed->first('subject'))->toBe('Hello JoséWorld');
});

it('assigns imap-compatible part numbers for mixed-related-alternative nesting', function (): void {
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: alice@example.com',
        'Subject: MIME map',
        'Content-Type: multipart/mixed; boundary="mix"',
        '',
        '--mix',
        'Content-Type: multipart/related; boundary="rel"',
        '',
        '--rel',
        'Content-Type: multipart/alternative; boundary="alt"',
        '',
        '--alt',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Plain body',
        '--alt',
        'Content-Type: text/html; charset=UTF-8',
        '',
        '<p>HTML body</p>',
        '--alt--',
        '--rel',
        'Content-Type: image/png',
        'Content-Disposition: inline; filename="logo.png"',
        'Content-ID: <logo>',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('logo'),
        '--rel--',
        '--mix',
        'Content-Type: application/pdf',
        'Content-Disposition: attachment; filename="report.pdf"',
        'Content-Transfer-Encoding: base64',
        '',
        base64_encode('pdf'),
        '--mix--',
    ]);

    $email = (new RawEmailParser)->parse($raw);

    expect($email->textBody)->toContain('Plain body');
    expect($email->htmlBody)->toContain('<p>HTML body</p>');
    expect($email->attachments)->toHaveCount(2);
    expect($email->attachments[0]->filename)->toBe('logo.png');
    expect($email->attachments[1]->filename)->toBe('report.pdf');

    $partNumbers = [];
    $collect = function (?array $parts) use (&$collect, &$partNumbers): void {
        if (! is_array($parts)) {
            return;
        }

        foreach ($parts as $part) {
            Assert::assertInstanceOf(ParsedEmailPart::class, $part);
            if ($part->partNumber !== null) {
                $partNumbers[] = $part->partNumber;
            }

            if ($part->children !== []) {
                $collect($part->children);
            }
        }
    };
    $collect($email->parts);

    expect($partNumbers)->toContain('1', '1.1', '1.1.1', '1.1.2', '1.2', '2');
});

it('keeps attachment parts out of selected text and html body content', function (): void {
    $raw = implode("\r\n", [
        'From: sender@example.com',
        'To: alice@example.com',
        'Subject: Body selection',
        'Content-Type: multipart/mixed; boundary="mix"',
        '',
        '--mix',
        'Content-Type: multipart/alternative; boundary="alt"',
        '',
        '--alt',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Chosen plain text',
        '--alt',
        'Content-Type: text/html; charset=UTF-8',
        '',
        '<p>Chosen html</p>',
        '--alt--',
        '--mix',
        'Content-Type: text/plain; charset=UTF-8; name="notes.txt"',
        'Content-Disposition: attachment; filename="notes.txt"',
        '',
        'attachment plain content',
        '--mix--',
    ]);

    $email = (new RawEmailParser)->parse($raw);

    expect($email->textBody)->toBe('Chosen plain text');
    expect($email->htmlBody)->toBe('<p>Chosen html</p>');
    expect($email->attachments)->toHaveCount(1);
    expect($email->attachments[0]->filename)->toBe('notes.txt');
});


it('prevents overlapping spool consumers from returning the same message', function (): void {
    $directory = __DIR__.'/.tmp-spool-claim-'.bin2hex(random_bytes(4));
    mkdir($directory, 0775, true);
    file_put_contents(
        $directory.'/20260101_000001_a.eml',
        "From: sender@example.com\r\nTo: a@example.com\r\nSubject: A\r\n\r\nBody A",
    );

    $parser = new class($directory) implements EmailParser
    {
        public ?ParsedEmail $nested = null;

        public function __construct(private string $directory) {}

        /**
         * @throws \InvalidArgumentException
         *
         * @throws \RuntimeException
         *
         * @throws \Infocyph\TalkingBytes\Email\Exception\EmailParseException
         */
        #[\Override]
        public function parse(string $rawEmail, array $metadata = []): ParsedEmail
        {
            $this->nested = (new SpoolEmailReceiver(
                new SpoolConfig($this->directory, lockBeforeRead: true),
                deleteAfterRead: true,
            ))->receiveParsed();

            return (new RawEmailParser())->parse($rawEmail, $metadata);
        }
    };

    $received = (new SpoolEmailReceiver(
        new SpoolConfig($directory, lockBeforeRead: true),
        parser: $parser,
        deleteAfterRead: true,
    ))->receiveParsed();

    expect($received?->subject)->toBe('A');
    expect($parser->nested)->toBeNull();
    expect(talkingBytesFixtureGlob($directory.'/*.eml'))->toBe([]);
    expect(talkingBytesFixtureGlob($directory.'/*.processing'))->toBe([]);

    rmdir($directory);
});


it('keeps a claimed spool message exclusive across independent processes', function (): void {
    $directory = sys_get_temp_dir().'/tb-spool-process-'.bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $source = $directory.'/20260101_000001_a.eml';
    $marker = $directory.'/claimed';
    $firstOutput = $directory.'/first.json';
    $secondOutput = $directory.'/second.json';
    file_put_contents($source, "From: sender@example.com\r\nTo: a@example.com\r\nSubject: A\r\n\r\nBody");

    $first = proc_open(
        [PHP_BINARY, __DIR__.'/Fixtures/spool-consumer.php', 'hold', 'legacy', 'first.json'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $firstPipes,
        $directory,
    );
    Assert::assertIsResource($first);

    $deadline = microtime(true) + 2.0;
    while (!is_file($marker) && microtime(true) < $deadline) {
        usleep(10_000);
    }
    expect(is_file($marker))->toBeTrue();

    $second = proc_open(
        [PHP_BINARY, __DIR__.'/Fixtures/spool-consumer.php', 'consume', 'legacy', 'second.json'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $secondPipes,
        $directory,
    );
    Assert::assertIsResource($second);

    foreach ([$firstPipes, $secondPipes] as $pipes) {
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
    }

    expect(proc_close($second))->toBe(0);
    expect(proc_close($first))->toBe(0);

    $firstResult = json_decode((string) file_get_contents($firstOutput), true);
    $secondResult = json_decode((string) file_get_contents($secondOutput), true);

    Assert::assertIsArray($firstResult);
    Assert::assertIsArray($secondResult);
    expect($firstResult['subject'] ?? null)->toBe('A');
    expect($secondResult['subject'] ?? null)->toBeNull();
    expect(talkingBytesFixtureGlob($directory.'/*.eml'))->toBe([]);
    expect(talkingBytesFixtureGlob($directory.'/*.processing'))->toBe([]);

    foreach (talkingBytesFixtureGlob($directory.'/*') as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($directory);
});

it('leaves a crash-time spool claim recoverable without duplicating consumption', function (): void {
    $directory = sys_get_temp_dir().'/tb-spool-crash-'.bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $source = $directory.'/20260101_000001_a.eml';
    file_put_contents($source, "From: sender@example.com\r\nTo: a@example.com\r\nSubject: Crash\r\n\r\nBody");

    $process = proc_open(
        [PHP_BINARY, __DIR__.'/Fixtures/spool-consumer.php', 'crash', 'legacy', 'crash.json'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $directory,
    );
    Assert::assertIsResource($process);
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    expect(proc_close($process))->toBe(0);

    $claims = talkingBytesFixtureGlob($directory.'/.'.'*.processing');
    expect($claims)->toHaveCount(1);
    expect(is_file($source))->toBeFalse();

    expect(rename($claims[0], $source))->toBeTrue();
    $recovered = (new SpoolEmailReceiver(
        new SpoolConfig($directory, lockBeforeRead: true),
        deleteAfterRead: true,
    ))->receiveParsed();

    expect($recovered?->subject)->toBe('Crash');
    expect(is_file($source))->toBeFalse();

    foreach (talkingBytesFixtureGlob($directory.'/*') as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($directory);
});

it('rejects canonical spool directory overlap and ignores symlink message inputs', function (): void {
    $directory = sys_get_temp_dir().'/tb-spool-path-'.bin2hex(random_bytes(6));
    $outside = sys_get_temp_dir().'/tb-spool-outside-'.bin2hex(random_bytes(6)).'.eml';
    mkdir($directory, 0775, true);

    expect(fn() => new SpoolConfig($directory, processingDirectory: $directory.'/.'))
        ->toThrow(InvalidArgumentException::class, 'must not overlap');

    file_put_contents($outside, "From: sender@example.com\r\nTo: a@example.com\r\nSubject: Link\r\n\r\nBody");
    $link = $directory.'/linked.eml';
    set_error_handler(static fn(): bool => true, E_WARNING);
    try {
        $linked = symlink($outside, $link);
    } finally {
        restore_error_handler();
    }

    if ($linked) {
        $received = (new SpoolEmailReceiver(new SpoolConfig($directory), deleteAfterRead: true))->receiveParsed();
        expect($received)->toBeNull();
        expect(is_file($outside))->toBeTrue();
        unlink($link);
    }

    unlink($outside);
    rmdir($directory);
});

it('avoids success target collisions and preserves sources when cross-device claim is unavailable', function (): void {
    $directory = sys_get_temp_dir().'/tb-spool-collision-'.bin2hex(random_bytes(6));
    $success = $directory.'/success';
    mkdir($success, 0775, true);
    $source = $directory.'/20260101_000001_a.eml';
    file_put_contents($source, "From: sender@example.com\r\nTo: a@example.com\r\nSubject: Collision\r\n\r\nBody");
    file_put_contents($success.'/20260101_000001_a.eml', 'existing');

    $received = (new SpoolEmailReceiver(
        new SpoolConfig($directory),
        moveAfterRead: $success,
    ))->receiveParsed();

    expect($received?->subject)->toBe('Collision');
    expect(file_get_contents($success.'/20260101_000001_a.eml'))->toBe('existing');
    expect(talkingBytesFixtureGlob($success.'/20260101_000001_a-*.eml'))->toHaveCount(1);

    foreach (talkingBytesFixtureGlob($success.'/*') as $path) {
        unlink($path);
    }
    rmdir($success);

    $sharedMemory = '/dev/shm';
    $sourceStat = stat($directory);
    $targetStat = stat($sharedMemory);
    $sourceDevice = is_array($sourceStat) ? $sourceStat['dev'] : null;
    $targetDevice = is_array($targetStat) ? $targetStat['dev'] : null;
    if (is_dir($sharedMemory) && is_writable($sharedMemory)
        && is_int($sourceDevice) && is_int($targetDevice) && $sourceDevice !== $targetDevice
    ) {
        $processing = $sharedMemory.'/tb-spool-processing-'.bin2hex(random_bytes(6));
        mkdir($processing, 0775, true);
        $crossSource = $directory.'/20260101_000002_b.eml';
        file_put_contents($crossSource, "From: sender@example.com\r\nTo: b@example.com\r\nSubject: Cross\r\n\r\nBody");

        $cross = (new SpoolEmailReceiver(
            new SpoolConfig($directory, processingDirectory: $processing),
            deleteAfterRead: true,
        ))->receiveParsed();

        expect($cross)->toBeNull();
        expect(is_file($crossSource))->toBeTrue();
        unlink($crossSource);
        rmdir($processing);
    }

    rmdir($directory);
});


it('keeps spool peek non-destructive across oversized unreadable and parser failures', function (): void {
    $directory = sys_get_temp_dir().'/tb-spool-peek-safe-'.bin2hex(random_bytes(6));
    $failed = $directory.'/failed';
    mkdir($directory, 0775, true);

    try {
        $oversized = $directory.'/20260101_000001_oversized.eml';
        file_put_contents($oversized, str_repeat('X', 64));
        $oversizedReceiver = new SpoolEmailReceiver(
            new SpoolConfig($directory, maxMessageBytes: 16),
            deleteAfterRead: true,
            failedDirectory: $failed,
        );

        expect($oversizedReceiver->peek())->toBeNull()
            ->and(is_file($oversized))->toBeTrue()
            ->and(is_dir($failed) ? (talkingBytesFixtureGlob($failed.'/*')) : [])->toBe([]);

        unlink($oversized);

        $unreadable = $directory.'/20260101_000002_unreadable.eml';
        file_put_contents($unreadable, "From: sender@example.com\r\nTo: a@example.com\r\nSubject: Unreadable\r\n\r\nBody");
        chmod($unreadable, 0000);

        try {
            $unreadableReceiver = new SpoolEmailReceiver(
                new SpoolConfig($directory),
                deleteAfterRead: true,
                failedDirectory: $failed,
            );
            expect($unreadableReceiver->peek())->toBeNull()
                ->and(is_file($unreadable))->toBeTrue()
                ->and(is_dir($failed) ? (talkingBytesFixtureGlob($failed.'/*')) : [])->toBe([]);
        } finally {
            chmod($unreadable, 0600);
        }

        unlink($unreadable);

        $rejected = $directory.'/20260101_000003_rejected.eml';
        file_put_contents($rejected, "From: sender@example.com\r\nTo: a@example.com\r\nSubject: Rejected\r\n\r\nBody");
        $rejectingParser = new class implements EmailParser
        {
            /** @throws \RuntimeException */
            #[\Override]
            public function parse(string $rawEmail, array $metadata = []): never
            {
                unset($rawEmail, $metadata);

                throw new RuntimeException('Synthetic parser rejection.');
            }
        };
        $rejectedReceiver = new SpoolEmailReceiver(
            new SpoolConfig($directory),
            parser: $rejectingParser,
            deleteAfterRead: true,
            failedDirectory: $failed,
        );

        expect($rejectedReceiver->peek())->toBeNull()
            ->and(is_file($rejected))->toBeTrue()
            ->and(is_dir($failed) ? (talkingBytesFixtureGlob($failed.'/*')) : [])->toBe([]);
    } finally {
        foreach (talkingBytesFixtureGlob($failed.'/*') as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($failed)) {
            rmdir($failed);
        }
        foreach (talkingBytesFixtureGlob($directory.'/*') as $path) {
            if (is_file($path)) {
                chmod($path, 0600);
                unlink($path);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});

it('preserves parser defaults and explicit parser policy at construction', function (): void {
    $raw = "Subject: defaults\r\n\r\nBody";
    $implicit = new RawEmailParser();
    $explicit = new RawEmailParser(
        headerParser: new HeaderParser(),
        limits: new \Infocyph\TalkingBytes\Email\Config\EmailLimits(),
    );
    $defaulted = new RawEmailParser(headerParser: null, limits: null);

    expect($implicit->parse($raw)->subject)->toBe('defaults')
        ->and($explicit->parse($raw)->subject)->toBe('defaults')
        ->and($defaulted->parse($raw)->subject)->toBe('defaults');

    $restricted = new RawEmailParser(limits: new \Infocyph\TalkingBytes\Email\Config\EmailLimits(maxMessageBytes: 1));
    expect(fn() => $restricted->parse($raw))->toThrow(EmailParseException::class);
});
