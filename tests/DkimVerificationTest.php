<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Email\Config\DkimConfig;
use Infocyph\TalkingBytes\Email\Dkim\DkimCanonicalizer;
use Infocyph\TalkingBytes\Email\Dkim\DkimSigner;
use Infocyph\TalkingBytes\Email\Dkim\DkimVerifier;
use Infocyph\TalkingBytes\Email\Dkim\StaticDkimPublicKeyResolver;
use Infocyph\TalkingBytes\Email\Parser\RawEmailParser;
use Infocyph\TalkingBytes\Email\Dkim\DnsDkimPublicKeyResolver;
use Infocyph\TalkingBytes\Email\EmailMessage;
use Infocyph\TalkingBytes\Email\Enum\DkimAlgorithm;
use Infocyph\TalkingBytes\Email\System\RawEmailBuilder;
use Infocyph\TalkingBytes\Email\Testing\FakeEmailTransport;
use Infocyph\TalkingBytes\Email\Transport\DkimSigningTransport;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Fixtures/openssl.php';

/**
 * @return array{string, string}
 *
 * @throws \RuntimeException
 */
function dkimBuildKeyPair(): array
{
    $configPath = sys_get_temp_dir().'/tb-openssl-'.bin2hex(random_bytes(6)).'.cnf';
    file_put_contents(
        $configPath,
        "openssl_conf = openssl_init\n\n[openssl_init]\nproviders = provider_sect\n\n[provider_sect]\ndefault = default_sect\n\n[default_sect]\nactivate = 1\n",
    );

    $resource = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
        'private_key_bits' => 1024,
        'config' => $configPath,
    ]);

    if ($resource === false) {
        unlink($configPath);

        throw new RuntimeException('Unable to generate DKIM test key pair.');
    }

    $privateKey = '';
    if (! openssl_pkey_export($resource, $privateKey, null, ['config' => $configPath])) {
        unlink($configPath);

        throw new RuntimeException('Unable to export DKIM private key.');
    }

    $details = openssl_pkey_get_details($resource);
    if (! is_array($details) || ! is_string($details['key'] ?? null)) {
        unlink($configPath);

        throw new RuntimeException('Unable to export DKIM public key.');
    }

    unlink($configPath);

    $privateKey = talkingBytesOpenSslOutput($privateKey);

    return [$privateKey, talkingBytesOpenSslOutput($details['key'])];
}

/**
 * @return array<string, string>
 */
function dkimParseTags(string $value): array
{
    $tags = [];
    foreach (explode(';', $value) as $part) {
        $part = trim($part);
        if ($part === '' || ! str_contains($part, '=')) {
            continue;
        }

        [$name, $tagValue] = array_pad(explode('=', $part, 2), 2, '');
        $tags[trim($name)] = trim($tagValue);
    }

    return $tags;
}

/**
 * @return list<string>
 */
function dkimUnfoldedHeaders(string $headers): array
{
    $lines = preg_split('/\r\n/', $headers) ?: [];
    $result = [];

    foreach ($lines as $line) {
        if ($line === '') {
            continue;
        }

        if (($line[0] ?? '') === ' ' || ($line[0] ?? '') === "\t") {
            $previous = array_pop($result);
            if ($previous !== null) {
                $result[] = $previous . ' '.ltrim($line);
            }

            continue;
        }

        $result[] = $line;
    }

    return $result;
}

function dkimFindHeaderValue(string $headers, string $name): ?string
{
    $needle = strtolower($name).':';
    $matches = [];

    foreach (dkimUnfoldedHeaders($headers) as $line) {
        if (! str_starts_with(strtolower($line), $needle)) {
            continue;
        }

        $matches[] = ltrim(substr($line, strlen($needle)));
    }

    if ($matches === []) {
        return null;
    }

    return $matches[array_key_last($matches)];
}

it('generates a verifiable DKIM signature and matching body hash', function (): void {
    [$privateKey, $publicKey] = dkimBuildKeyPair();

    $message = EmailMessage::new()
        ->from('sender@example.com')
        ->to('alice@example.com')
        ->subject('DKIM')
        ->text("Line 1\r\nLine 2");

    $raw = (new RawEmailBuilder)->build($message, includeSubject: true);
    $config = new DkimConfig('example.com', 'selector', $privateKey);

    $signer = new DkimSigner;
    $headerLine = $signer->buildSignatureHeader($raw->headers, $raw->body, $config);
    $headerValue = trim(substr($headerLine, strlen('DKIM-Signature:')));
    $tags = dkimParseTags($headerValue);

    expect($tags)->toHaveKeys(['h', 'bh', 'b', 'd', 's']);

    $canonicalizer = new DkimCanonicalizer;
    $expectedBh = base64_encode(hash('sha256', $canonicalizer->canonicalizeBody($raw->body), true));
    expect($tags['bh'])->toBe($expectedBh);

    $signedHeaders = array_filter(array_map('trim', explode(':', strtolower($tags['h']))));
    $canonicalized = [];

    foreach ($signedHeaders as $headerName) {
        $value = dkimFindHeaderValue($raw->headers, $headerName);
        Assert::assertNotNull($value);

        $canonicalized[] = $canonicalizer->canonicalizeHeader($headerName, $value);
    }

    $withoutSignatureValue = preg_replace('/\bb=[^;]*/', 'b=', $headerValue, 1);
    Assert::assertNotNull($withoutSignatureValue);
    $canonicalized[] = $canonicalizer->canonicalizeHeader('dkim-signature', $withoutSignatureValue);

    $verificationPayload = implode("\r\n", $canonicalized);
    $signatureBinary = base64_decode($tags['b'], true);
    Assert::assertIsString($signatureBinary);

    $verified = openssl_verify($verificationPayload, $signatureBinary, $publicKey, OPENSSL_ALGO_SHA256);
    expect($verified)->toBe(1);
});

it('adds dkim-signature header via signing transport decorator', function (): void {
    [$privateKey] = dkimBuildKeyPair();

    $inner = new FakeEmailTransport;
    $transport = new DkimSigningTransport($inner, new DkimConfig('example.com', 'selector', $privateKey));

    $result = $transport->send(
        EmailMessage::new()
            ->from('sender@example.com')
            ->to('alice@example.com')
            ->subject('Decorated')
            ->text('Body'),
    );

    expect($result->successful)->toBeTrue();
    $sent = $inner->sentMessages();
    expect($sent)->toHaveCount(1);
    expect($sent[0]->dkimSignatures())->toHaveCount(1);
    expect($sent[0]->dkimSignatures()[0])->toContain('v=1');
});

it('builds dkim config from private key helpers', function (): void {
    [$privateKey] = dkimBuildKeyPair();
    $path = sys_get_temp_dir().'/tb-dkim-key-'.bin2hex(random_bytes(4)).'.pem';
    file_put_contents($path, $privateKey);

    $fromPath = DkimConfig::fromPrivateKeyPath('example.com', 'selector', $path);
    $fromString = DkimConfig::fromPrivateKeyString('example.com', 'selector', $privateKey);

    expect($fromPath->privateKey)->toBe($privateKey);
    expect($fromString->privateKey)->toBe($privateKey);

    unlink($path);
});

it('signs with the supported Ed25519 DKIM algorithm', function (): void {
    $privateKey = base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES));

    $message = EmailMessage::new()
        ->from('sender@example.com')
        ->to('alice@example.com')
        ->subject('DKIM Alg')
        ->text('Body');

    $raw = (new RawEmailBuilder)->build($message, includeSubject: true);
    $config = DkimConfig::fromPrivateKeyString(
        'example.com',
        'selector',
        $privateKey,
        algorithm: DkimAlgorithm::Ed25519Sha256,
    );

    expect((new DkimSigner)->buildSignatureHeader($raw->headers, $raw->body, $config))
        ->toContain('a=ed25519-sha256');
});

it('resolves dkim txt records with split entries and ignores unrelated records', function (): void {
    $resolver = new DnsDkimPublicKeyResolver(static function (string $name, int $type): array {
        expect($name)->toBe('selector._domainkey.example.com');
        expect($type)->toBe(DNS_TXT);

        return [
            ['txt' => 'google-site-verification=abc123'],
            ['entries' => ['v=DKIM1; k=rsa; ', 'p=abcDEF123']],
        ];
    });

    $record = $resolver->resolve('example.com', 'selector');

    expect($record)->toBe('v=DKIM1; k=rsa; p=abcDEF123');
});

it('treats dkim txt records with empty or whitespace p tags as revoked', function (): void {
    foreach (['v=DKIM1; p=', 'v=DKIM1; p =   '] as $record) {
        $resolver = new DnsDkimPublicKeyResolver(static function (string $name, int $type) use ($record): array {
            expect($name)->toBe('selector._domainkey.example.com');
            expect($type)->toBe(DNS_TXT);

            return [['txt' => $record]];
        });

        expect($resolver->resolve('example.com', 'selector'))->toBeNull();
    }
});


/**
 * @param list<string> $signedHeaderNames
 */
function dkimBuildIndependentRsaSignature(
    string $headers,
    string $body,
    string $privateKey,
    array $signedHeaderNames,
    string $extraTags = '',
): string {
    $canonicalizer = new DkimCanonicalizer();
    $bodyHash = base64_encode(hash('sha256', $canonicalizer->canonicalizeBody($body, 'relaxed'), true));
    $h = implode(':', $signedHeaderNames);
    $value = 'v=1; a=rsa-sha256; c=relaxed/relaxed; d=example.com; s=selector; h='
        . $h . '; bh=' . $bodyHash . '; ' . $extraTags . 'b=';

    $used = [];
    $canonicalized = [];
    $headerLines = dkimUnfoldedHeaders($headers);
    foreach ($signedHeaderNames as $wanted) {
        $found = null;
        for ($index = count($headerLines) - 1; $index >= 0; $index--) {
            if (isset($used[$index]) || !str_contains($headerLines[$index], ':')) {
                continue;
            }
            [$name, $headerValue] = array_pad(explode(':', $headerLines[$index], 2), 2, '');
            if (strtolower(trim($name)) !== strtolower($wanted)) {
                continue;
            }
            $found = $index;
            $used[$index] = true;
            $canonicalized[] = $canonicalizer->canonicalizeHeader($name, $headerValue, 'relaxed');
            break;
        }

        if ($found === null) {
            continue;
        }
    }

    $canonicalized[] = $canonicalizer->canonicalizeHeader('dkim-signature', $value, 'relaxed');
    $input = implode("\r\n", $canonicalized);
    $signature = '';
    expect(openssl_sign($input, $signature, $privateKey, OPENSSL_ALGO_SHA256))->toBeTrue();
    $signature = talkingBytesOpenSslOutput($signature);

    return 'DKIM-Signature: ' . $value . base64_encode($signature);
}

it('signs ed25519 dkim over the sha256 digest and verifies independently', function (): void {
    $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
    $pair = sodium_crypto_sign_seed_keypair($seed);
    $publicKey = sodium_crypto_sign_publickey($pair);

    $message = EmailMessage::new()
        ->from('sender@example.com')
        ->to('alice@example.com')
        ->subject('Ed25519 digest')
        ->text('Body');
    $raw = (new RawEmailBuilder())->build($message, includeSubject: true);
    $config = DkimConfig::fromPrivateKeyString(
        'example.com',
        'selector',
        base64_encode($seed),
        algorithm: DkimAlgorithm::Ed25519Sha256,
    );

    $headerLine = (new DkimSigner())->buildSignatureHeader($raw->headers, $raw->body, $config);
    $headerValue = trim(substr($headerLine, strlen('DKIM-Signature:')));
    $tags = dkimParseTags($headerValue);
    $canonicalizer = new DkimCanonicalizer();
    $canonicalized = [];

    foreach (array_filter(array_map('trim', explode(':', strtolower($tags['h'])))) as $headerName) {
        $value = dkimFindHeaderValue($raw->headers, $headerName);
        Assert::assertNotNull($value);
        $canonicalized[] = $canonicalizer->canonicalizeHeader($headerName, $value);
    }

    $withoutSignature = preg_replace('/\bb=[^;]*/', 'b=', $headerValue, 1);
    Assert::assertIsString($withoutSignature);
    $canonicalized[] = $canonicalizer->canonicalizeHeader('dkim-signature', $withoutSignature);
    $input = implode("\r\n", $canonicalized);
    $signature = base64_decode($tags['b'], true);
    if (!is_string($signature) || $signature === '') {
        throw new RuntimeException('Generated Ed25519 DKIM signature was not valid base64.');
    }

    expect(sodium_crypto_sign_verify_detached(
        $signature,
        hash('sha256', $input, true),
        $publicKey,
    ))->toBeTrue();
    expect(sodium_crypto_sign_verify_detached($signature, $input, $publicKey))->toBeFalse();

    $signed = (new RawEmailParser())->parse($headerLine . "\r\n" . $raw->headers . "\r\n\r\n" . $raw->body);
    $resolver = new StaticDkimPublicKeyResolver([
        'selector._domainkey.example.com' => 'v=DKIM1; k=ed25519; p=' . base64_encode($publicKey),
    ]);
    expect((new DkimVerifier($resolver))->verify($signed)->valid)->toBeTrue();
});

it('canonicalizes an empty relaxed dkim body to zero bytes', function (): void {
    $canonicalizer = new DkimCanonicalizer();

    expect($canonicalizer->canonicalizeBody('', 'relaxed'))->toBe('');
    expect($canonicalizer->canonicalizeBody("\r\n\r\n", 'relaxed'))->toBe('');
    expect($canonicalizer->canonicalizeBody('', 'simple'))->toBe("\r\n");
});

it('accepts valid oversigned absent header occurrences', function (): void {
    [$privateKey, $publicKey] = dkimBuildKeyPair();
    $raw = (new RawEmailBuilder())->build(
        EmailMessage::new()
            ->from('sender@example.com')
            ->to('alice@example.com')
            ->subject('Oversigned')
            ->text('Body'),
        includeSubject: true,
    );

    $signature = dkimBuildIndependentRsaSignature(
        $raw->headers,
        $raw->body,
        $privateKey,
        ['from', 'from'],
    );
    $parsed = (new RawEmailParser())->parse($signature . "\r\n" . $raw->headers . "\r\n\r\n" . $raw->body);
    $record = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $publicKey);
    $resolver = new StaticDkimPublicKeyResolver([
        'selector._domainkey.example.com' => 'v=DKIM1; k=rsa; p=' . (string) $record,
    ]);

    expect((new DkimVerifier($resolver))->verify($parsed)->valid)->toBeTrue();
});

it('enforces strict identity domains from dkim key flags', function (): void {
    [$privateKey, $publicKey] = dkimBuildKeyPair();
    $raw = (new RawEmailBuilder())->build(
        EmailMessage::new()
            ->from('sender@example.com')
            ->to('alice@example.com')
            ->subject('Strict identity')
            ->text('Body'),
        includeSubject: true,
    );

    $signature = dkimBuildIndependentRsaSignature(
        $raw->headers,
        $raw->body,
        $privateKey,
        ['from'],
        'i=user@sub.example.com; ',
    );
    $parsed = (new RawEmailParser())->parse($signature . "\r\n" . $raw->headers . "\r\n\r\n" . $raw->body);
    $record = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $publicKey);
    $resolver = new StaticDkimPublicKeyResolver([
        'selector._domainkey.example.com' => 'v=DKIM1; k=rsa; t=s; p=' . (string) $record,
    ]);

    $result = (new DkimVerifier($resolver))->verify($parsed);

    expect($result->valid)->toBeFalse();
    expect($result->reason)->toContain('strict identity');
});


it('verifies the RFC 8463 Appendix A ed25519 example', function (): void {
    $raw = implode("\r\n", [
        'DKIM-Signature: v=1; a=ed25519-sha256; c=relaxed/relaxed;',
        ' d=football.example.com; i=@football.example.com;',
        ' q=dns/txt; s=brisbane; t=1528637909; h=from : to :',
        ' subject : date : message-id : from : subject : date;',
        ' bh=2jUSOH9NhtVGCQWNr9BrIAPreKQjO6Sn7XIkfJVOzv8=;',
        ' b=/gCrinpcQOoIfuHNQIbq4pgh9kyIK3AQUdt9OdqQehSwhEIug4D11Bus',
        ' Fa3bT3FY5OsU7ZbnKELq+eXdp1Q1Dw==',
        'From: Joe SixPack <joe@football.example.com>',
        'To: Suzie Q <suzie@shopping.example.net>',
        'Subject: Is dinner ready?',
        'Date: Fri, 11 Jul 2003 21:00:37 -0700 (PDT)',
        'Message-ID: <20030712040037.46341.5F8J@football.example.com>',
        '',
        'Hi.',
        '',
        'We lost the game.  Are you hungry yet?',
        '',
        'Joe.',
        '',
    ]);

    $parsed = (new RawEmailParser())->parse($raw);
    $publicKey = '11qYAYKxCrfVS/7TyWQHOg7hcvPapiMlrwIaaPcHURo=';
    $resolver = new StaticDkimPublicKeyResolver([
        'brisbane._domainkey.football.example.com'
            => 'v=DKIM1; k=ed25519; p=' . $publicKey,
    ]);

    $result = (new DkimVerifier($resolver))->verify($parsed);

    expect($result->valid)->toBeTrue();
    expect($result->domain)->toBe('football.example.com');
    expect($result->selector)->toBe('brisbane');

    $dnsResolver = new DnsDkimPublicKeyResolver(static function (string $name, int $type) use ($publicKey): array {
        expect($name)->toBe('brisbane._domainkey.football.example.com');
        expect($type)->toBe(DNS_TXT);

        return [['txt' => 'k=ed25519; p=' . $publicKey]];
    });
    expect((new DkimVerifier($dnsResolver))->verify($parsed)->valid)->toBeTrue();
});


it('verifyAll retains sibling dkim fields that are themselves signed', function (): void {
    [$privateKey, $publicKey] = dkimBuildKeyPair();
    $raw = (new RawEmailBuilder())->build(
        EmailMessage::new()
            ->from('sender@example.com')
            ->to('alice@example.com')
            ->subject('Multi DKIM')
            ->text('Body'),
        includeSubject: true,
    );

    $first = (new DkimSigner())->buildSignatureHeader(
        $raw->headers,
        $raw->body,
        new DkimConfig('example.com', 'selector', $privateKey),
    );
    $second = dkimBuildIndependentRsaSignature(
        $first . "\r\n" . $raw->headers,
        $raw->body,
        $privateKey,
        ['dkim-signature', 'from'],
    );

    $parsed = (new RawEmailParser())->parse(
        $second . "\r\n" . $first . "\r\n" . $raw->headers . "\r\n\r\n" . $raw->body,
    );
    $record = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $publicKey);
    $resolver = new StaticDkimPublicKeyResolver([
        'selector._domainkey.example.com' => 'v=DKIM1; k=rsa; p=' . (string) $record,
    ]);

    $report = (new DkimVerifier($resolver))->verifyAll($parsed);

    expect($report->results)->toHaveCount(2);
    expect($report->allValid())->toBeTrue();
});

it('rejects ambiguous dkim dns key records and accepts an omitted key version tag', function (): void {
    $ambiguous = new DnsDkimPublicKeyResolver(static fn(): array => [
        ['txt' => 'v=DKIM1; k=rsa; p=abc'],
        ['txt' => 'k=rsa; p=def'],
    ]);
    expect($ambiguous->resolve('example.com', 'selector'))->toBeNull();

    [$privateKey, $publicKey] = dkimBuildKeyPair();
    $raw = (new RawEmailBuilder())->build(
        EmailMessage::new()
            ->from('sender@example.com')
            ->to('alice@example.com')
            ->subject('Optional key version')
            ->text('Body'),
    );
    $signature = (new DkimSigner())->buildSignatureHeader(
        $raw->headers,
        $raw->body,
        new DkimConfig('example.com', 'selector', $privateKey),
    );
    $record = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $publicKey);
    $staticResolver = new StaticDkimPublicKeyResolver([
        'selector._domainkey.example.com' => 'k=rsa; p=' . (string) $record,
    ]);

    $parsed = (new RawEmailParser())->parse(
        $signature . "\r\n" . $raw->headers . "\r\n\r\n" . $raw->body,
    );
    expect((new DkimVerifier($staticResolver))->verify($parsed)->valid)->toBeTrue();

    $dnsResolver = new DnsDkimPublicKeyResolver(static function (string $name, int $type) use ($record): array {
        expect($name)->toBe('selector._domainkey.example.com');
        expect($type)->toBe(DNS_TXT);

        return [['txt' => 'k = rsa; p = ' . (string) $record]];
    });

    expect((new DkimVerifier($dnsResolver))->verify($parsed)->valid)->toBeTrue();
});
