<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Email\Config\SmtpConfig;
use Infocyph\TalkingBytes\Email\Email;
use Infocyph\TalkingBytes\Email\Emailer;
use Infocyph\TalkingBytes\Email\EmailMessage;
use Infocyph\TalkingBytes\Email\Enum\SmtpSecurity;
use Infocyph\TalkingBytes\Email\Parser\RawEmailParser;
use PHPUnit\Framework\Assert;

if (getenv('RUN_MAILPIT_INTEGRATION') !== '1') {
    return;
}

/** @throws \InvalidArgumentException */
function mailpitApiBase(): string
{
    return match (getenv('MAILPIT_API_BASE')) {
        false, '', '0', 'http://127.0.0.1:8025', 'http://127.0.0.1:8025/' => 'http://127.0.0.1:8025',
        'http://localhost:8025', 'http://localhost:8025/' => 'http://localhost:8025',
        default => throw new InvalidArgumentException('Mailpit integration requires its local test service.'),
    };
}

/** @throws \InvalidArgumentException */
function mailpitEmailer(): Emailer
{
    $host = getenv('SMTP_HOST');
    $port = getenv('SMTP_PORT');

    return Email::sender()->usingSmtp(new SmtpConfig(
        host: match ($host) {
            false, '', '0', '127.0.0.1' => '127.0.0.1',
            'localhost' => 'localhost',
            default => throw new InvalidArgumentException('SMTP integration requires its local test service.'),
        },
        port: match ($port) {
            false, '', '0' => 1025,
            default => (int) $port,
        },
        security: SmtpSecurity::None,
        timeoutSeconds: 10,
        localDomain: 'localhost',
    ));
}

beforeEach(function (): void {
    $apiBase = mailpitApiBase();
    waitForMailpitApiReady($apiBase);
    mailpitRequest($apiBase, 'DELETE', '/api/v1/messages', expectJson: false);
});

afterEach(function (): void {
    mailpitRequest(mailpitApiBase(), 'DELETE', '/api/v1/messages', expectJson: false);
});

it('verifies outbound and inbound-style SMTP flows against Mailpit API', function (): void {
    $apiBase = mailpitApiBase();
    $emailer = mailpitEmailer();

    $outbound = EmailMessage::new()
        ->from('system@talkingbytes.local')
        ->to('user@example.com')
        ->subject('Welcome to TalkingBytes')
        ->text('Thank you for joining.');

    $outboundResult = $emailer->send($outbound);
    expect($outboundResult->successful)->toBeTrue();

    $firstBatch = waitForMailpitMessages($apiBase, 1);
    $welcomeMessage = messageBySubject($firstBatch, 'Welcome to TalkingBytes');

    Assert::assertNotNull($welcomeMessage);
    expect(messageHasRecipient($welcomeMessage, 'user@example.com'))->toBeTrue();

    $reply = EmailMessage::new()
        ->from('user@example.com')
        ->to('support@talkingbytes.local')
        ->subject('Re: Welcome to TalkingBytes')
        ->text('Signup worked great.');

    $replyResult = $emailer->send($reply);
    expect($replyResult->successful)->toBeTrue();

    $secondBatch = waitForMailpitMessages($apiBase, 2);
    $replyMessage = messageBySubject($secondBatch, 'Re: Welcome to TalkingBytes');

    Assert::assertNotNull($replyMessage);
    expect(messageFromAddress($replyMessage))->toBe('user@example.com');
    expect(messageHasRecipient($replyMessage, 'support@talkingbytes.local'))->toBeTrue();
});

it('parses raw MIME message from Mailpit for inbound-style verification', function (): void {
    $apiBase = mailpitApiBase();
    $emailer = mailpitEmailer();

    $message = EmailMessage::new()
        ->from('billing@talkingbytes.local')
        ->to('customer@example.com')
        ->cc('audit@example.com')
        ->bcc('internal@example.com')
        ->subject('Invoice with attachment')
        ->text("Plain text body\r\nLine two")
        ->html('<p>Invoice <strong>details</strong></p><img src="cid:invoice-logo">')
        ->attachData('invoice-content', 'invoice.txt', 'text/plain')
        ->attachInlineData('inline-image-content', 'logo.png', 'invoice-logo', 'image/png');

    $result = $emailer->send($message);
    expect($result->successful)->toBeTrue();

    waitForMailpitMessages($apiBase, 1);
    $raw = mailpitRawMessage($apiBase, 'latest');

    expect($raw)->toContain('Subject: Invoice with attachment');
    expect($raw)->toContain('multipart/');
    expect($raw)->not->toContain("\r\nBcc:");

    $parsed = (new RawEmailParser())->parse($raw);

    expect($parsed->subjectOrEmpty())->toBe('Invoice with attachment');
    expect($parsed->fromEmail())->toBe('billing@talkingbytes.local');
    expect($parsed->attachmentCount())->toBeGreaterThanOrEqual(2);
    $hasHtmlPart = parsedPartTreeHasContentType($parsed->parts, 'text/html');
    expect($hasHtmlPart || str_contains(strtolower($raw), 'content-type: text/html'))->toBeTrue();
});

it('keeps BCC out of raw headers while preserving To and Cc', function (): void {
    $apiBase = mailpitApiBase();
    $emailer = mailpitEmailer();

    $message = EmailMessage::new()
        ->from('sender@talkingbytes.local')
        ->to('to@example.com')
        ->cc('cc@example.com')
        ->bcc('bcc@example.com')
        ->subject('Header visibility')
        ->text('Header visibility body');

    $result = $emailer->send($message);
    expect($result->successful)->toBeTrue();

    waitForMailpitMessages($apiBase, 1);
    $raw = mailpitRawMessage($apiBase, 'latest');
    $parsed = (new RawEmailParser())->parse($raw);

    expect($raw)->not->toContain("\r\nBcc:");
    expect($parsed->to->count())->toBeGreaterThanOrEqual(1);
    expect($parsed->cc->count())->toBeGreaterThanOrEqual(1);
});

it('preserves list and custom headers in real SMTP delivery', function (): void {
    $apiBase = mailpitApiBase();
    $emailer = mailpitEmailer();

    $message = EmailMessage::new()
        ->from('sender@talkingbytes.local')
        ->to('user@example.com')
        ->subject('List header check')
        ->text('List header body')
        ->listHeaders(
            listId: 'talkingbytes.list',
            unsubscribe: '<https://example.com/unsub>',
            subscribe: '<https://example.com/sub>',
        )
        ->oneClickUnsubscribe('https://example.com/unsub')
        ->header('X-Correlation-Id', 'tb-mailpit-1');

    $result = $emailer->send($message);
    expect($result->successful)->toBeTrue();

    waitForMailpitMessages($apiBase, 1);
    $raw = mailpitRawMessage($apiBase, 'latest');
    $parsed = (new RawEmailParser())->parse($raw);

    expect((string) $parsed->header('List-ID'))->toContain('talkingbytes.list');
    expect($parsed->header('List-Unsubscribe'))->toContain('https://example.com/unsub');
    expect($parsed->header('List-Unsubscribe-Post'))->toBe('List-Unsubscribe=One-Click');
    expect($parsed->header('X-Correlation-Id'))->toBe('tb-mailpit-1');
});

it('round-trips utf8 subject and display names through real SMTP', function (): void {
    $apiBase = mailpitApiBase();
    $emailer = mailpitEmailer();

    $message = EmailMessage::new()
        ->from('billing@talkingbytes.local', 'রিপোর্ট টিম')
        ->to('user@example.com')
        ->subject('ফেব্রুয়ারি রিপোর্ট')
        ->text('UTF-8 content');

    $result = $emailer->send($message);
    expect($result->successful)->toBeTrue();

    waitForMailpitMessages($apiBase, 1);
    $raw = mailpitRawMessage($apiBase, 'latest');
    $parsed = (new RawEmailParser())->parse($raw);

    expect($parsed->subjectOrEmpty())->toBe('ফেব্রুয়ারি রিপোর্ট');
    expect($parsed->from->first()?->name)->toBe('রিপোর্ট টিম');
});

it('extracts inline and regular attachments from real SMTP raw source', function (): void {
    $apiBase = mailpitApiBase();
    $emailer = mailpitEmailer();

    $message = EmailMessage::new()
        ->from('sender@talkingbytes.local')
        ->to('user@example.com')
        ->subject('Attachment extraction')
        ->text('Attachment extraction body')
        ->html('<p>Inline image below</p><img src="cid:logo-cid">')
        ->attachInlineData('inline-image-data', 'logo.png', 'logo-cid', 'image/png')
        ->attachData('pdf-content', 'invoice.pdf', 'application/pdf');

    $result = $emailer->send($message);
    expect($result->successful)->toBeTrue();

    waitForMailpitMessages($apiBase, 1);
    $raw = mailpitRawMessage($apiBase, 'latest');
    $parsed = (new RawEmailParser())->parse($raw);

    expect($parsed->attachmentCount())->toBeGreaterThanOrEqual(2);
    expect(array_any($parsed->attachments, static fn($attachment): bool => $attachment->isInline()))->toBeTrue();
    expect(array_any($parsed->attachments, static fn($attachment): bool => $attachment->safeFilename() === 'invoice.pdf'))->toBeTrue();
});

it('keeps multipart alternative plain and html bodies parseable', function (): void {
    $apiBase = mailpitApiBase();
    $emailer = mailpitEmailer();

    $message = EmailMessage::new()
        ->from('sender@talkingbytes.local')
        ->to('user@example.com')
        ->subject('Alternative body')
        ->text('This is plain body.')
        ->html('<p>This is <strong>HTML</strong> body.</p>');

    $result = $emailer->send($message);
    expect($result->successful)->toBeTrue();

    waitForMailpitMessages($apiBase, 1);
    $raw = mailpitRawMessage($apiBase, 'latest');
    $parsed = (new RawEmailParser())->parse($raw);

    $hasPlainPart = parsedPartTreeHasContentType($parsed->parts, 'text/plain');
    $hasHtmlPart = parsedPartTreeHasContentType($parsed->parts, 'text/html');

    expect($hasPlainPart || str_contains(strtolower($raw), 'content-type: text/plain'))->toBeTrue();
    expect($hasHtmlPart || str_contains(strtolower($raw), 'content-type: text/html'))->toBeTrue();
});

/**
 * @return array<string, mixed>
 *
 * @throws \RuntimeException
 */
function mailpitRequest(string $baseUrl, string $method, string $path, bool $expectJson = true): array
{
    if ($method === '') {
        throw new RuntimeException('Mailpit API method must not be empty.');
    }

    $handle = curl_init($baseUrl . $path);
    if ($handle === false) {
        throw new RuntimeException('Unable to initialize cURL for Mailpit API.');
    }

    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
    ]);

    $rawBody = curl_exec($handle);
    $statusCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($handle);
    if (!is_string($rawBody)) {
        throw new RuntimeException(sprintf('Mailpit API request failed: %s', $curlError));
    }

    if ($statusCode >= 400) {
        throw new RuntimeException(sprintf('Mailpit API returned HTTP %d for %s %s.', $statusCode, $method, $path));
    }

    if ($rawBody === '' || $expectJson === false) {
        return [];
    }

    $decoded = json_decode($rawBody, true);
    if (! is_array($decoded)) {
        throw new RuntimeException(sprintf(
            'Mailpit API returned invalid JSON for %s %s. Body preview: %s',
            $method,
            $path,
            substr($rawBody, 0, 200),
        ));
    }

    $payload = [];
    foreach ($decoded as $key => $value) {
        if (!is_string($key)) {
            throw new RuntimeException('Mailpit API returned a non-object JSON response.');
        }
        $payload[$key] = $value;
    }

    return $payload;
}

/** @throws \RuntimeException */
function waitForMailpitApiReady(string $baseUrl, float $timeoutSeconds = 10.0): void
{
    $deadline = microtime(true) + $timeoutSeconds;

    while (microtime(true) < $deadline) {
        try {
            $info = mailpitRequest($baseUrl, 'GET', '/api/v1/info');
            if ($info !== []) {
                return;
            }
        } catch (RuntimeException) {
            // Wait and retry until Mailpit API is ready.
        }

        usleep(100000);
    }

    throw new RuntimeException('Mailpit API did not become ready in time.');
}

/** @throws \RuntimeException */
function mailpitRawMessage(string $baseUrl, string $messageId = 'latest'): string
{
    $handle = curl_init($baseUrl . '/api/v1/message/' . rawurlencode($messageId) . '/raw');
    if ($handle === false) {
        throw new RuntimeException('Unable to initialize cURL for Mailpit raw message API.');
    }

    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
    ]);

    $rawBody = curl_exec($handle);
    $statusCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($handle);

    if ($rawBody === false) {
        throw new RuntimeException(sprintf('Mailpit raw message API request failed: %s', $curlError));
    }

    if ($statusCode >= 400) {
        throw new RuntimeException(sprintf('Mailpit raw message API returned HTTP %d.', $statusCode));
    }

    if (! is_string($rawBody) || trim($rawBody) === '') {
        throw new RuntimeException('Mailpit raw message API returned an empty body.');
    }

    return $rawBody;
}

/**
 * @return list<array<string, mixed>>
 *
 * @throws \RuntimeException
 */
function waitForMailpitMessages(string $baseUrl, int $atLeastTotal, float $timeoutSeconds = 10.0): array
{
    $deadline = microtime(true) + $timeoutSeconds;

    while (microtime(true) < $deadline) {
        $payload = mailpitRequest($baseUrl, 'GET', '/api/v1/messages');
        $messages = $payload['messages'] ?? [];
        $total = $payload['total'] ?? (is_array($messages) ? count($messages) : 0);
        if (!is_int($total)) {
            throw new RuntimeException('Mailpit API returned an invalid message count.');
        }

        if ($total >= $atLeastTotal && is_array($messages)) {
            /** @var list<array<string, mixed>> $messages */
            return $messages;
        }

        usleep(100000);
    }

    throw new RuntimeException(sprintf('Mailpit did not reach %d message(s) before timeout.', $atLeastTotal));
}

/**
 * @param list<array<string, mixed>> $messages
 *
 * @return null|array<string, mixed>
 */
function messageBySubject(array $messages, string $subject): ?array
{
    foreach ($messages as $message) {
        $candidate = $message['Subject'] ?? $message['subject'] ?? null;
        if (is_string($candidate) && $candidate === $subject) {
            return $message;
        }
    }

    return null;
}

/**
 * @param array<string, mixed> $message
 */
function messageFromAddress(array $message): ?string
{
    $from = $message['From'] ?? $message['from'] ?? null;
    if (is_array($from)) {
        $address = $from['Address'] ?? $from['address'] ?? null;

        return is_string($address) ? strtolower($address) : null;
    }

    return is_string($from) ? strtolower($from) : null;
}

/**
 * @param array<string, mixed> $message
 */
function messageHasRecipient(array $message, string $email): bool
{
    $needle = strtolower($email);
    $to = $message['To'] ?? $message['to'] ?? null;

    if (messageFromAddress(['From' => $to]) === $needle) {
        return true;
    }

    return is_array($to) && array_any(
        $to,
        static fn(mixed $recipient): bool => is_array($recipient)
            && messageFromAddress(['From' => $recipient]) === $needle,
    );
}

/**
 * @param list<Infocyph\TalkingBytes\Email\ValueObject\ParsedEmailPart> $parts
 */
function parsedPartTreeHasContentType(array $parts, string $contentTypePrefix): bool
{
    foreach ($parts as $part) {
        if (str_starts_with(strtolower($part->contentType), strtolower($contentTypePrefix))) {
            return true;
        }

        if ($part->children !== [] && parsedPartTreeHasContentType($part->children, $contentTypePrefix)) {
            return true;
        }
    }

    return false;
}
