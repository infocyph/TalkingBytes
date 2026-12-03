<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Core\Result\CommunicationResult;
use Infocyph\TalkingBytes\Core\Support\Clock;
use Infocyph\TalkingBytes\Email\Dkim\CachedDkimPublicKeyResolver;
use Infocyph\TalkingBytes\Email\Dkim\DkimHeaderTools;
use Infocyph\TalkingBytes\Email\Dkim\DkimPublicKeyResolver;
use Infocyph\TalkingBytes\Email\EmailMessage;
use Infocyph\TalkingBytes\Email\Exception\AttachmentException;
use Infocyph\TalkingBytes\Email\Parser\HeaderParser;
use Infocyph\TalkingBytes\Email\Testing\FakeEmailTransport;
use Infocyph\TalkingBytes\Email\Testing\SpyEmailTransport;
use Infocyph\TalkingBytes\Email\ValueObject\EmailAttachment;
use Infocyph\TalkingBytes\Http\Signing\HmacSha256Signer;
use Infocyph\TalkingBytes\Http\Signing\SignatureVerifier;
use Infocyph\TalkingBytes\Http\Stats\HttpTransferStats;
use Infocyph\TalkingBytes\Retry\NoRetryPolicy;
use Infocyph\TalkingBytes\Retry\RetryContext;
use PHPUnit\Framework\Assert;

it('caches positive and negative DKIM answers by monotonic lifetime and bounded capacity', function (): void {
    $wall = 1000.0;
    $time = 0.0;
    $clock = new Clock(
        static function () use (&$wall): float {
            return $wall;
        },
        static function () use (&$time): float {
            return $time;
        },
    );
    $resolver = new class implements DkimPublicKeyResolver
    {
        public int $calls = 0;

        #[\Override]
        public function resolve(string $domain, string $selector): ?string
        {
            $this->calls++;

            return $selector === 'missing' ? null : strtolower($domain) . ':' . strtolower($selector);
        }
    };
    $cache = new CachedDkimPublicKeyResolver($resolver, 10, 2, 2, $clock);
    expect($cache->resolve('example.test', 'key'))->toBe('example.test:key')
        ->and($cache->resolve('EXAMPLE.TEST', 'KEY'))->toBe('example.test:key')
        ->and($cache->resolve('example.test', 'missing'))->toBeNull()
        ->and($resolver->calls)->toBe(2);
    $wall += 10000.0;
    $time = 1.0;
    expect($clock->timestamp())->toBe($wall)->and($clock->monotonic())->toBe($time);
    expect($cache->resolve('example.test', 'missing'))->toBeNull()
        ->and($cache->resolve('example.test', 'key'))->toBe('example.test:key')
        ->and($resolver->calls)->toBe(2);
    $time = 2.0;
    expect($clock->monotonic())->toBe($time);
    expect($cache->resolve('example.test', 'missing'))->toBeNull()
        ->and($resolver->calls)->toBe(3);
    $time = 10.0;
    expect($clock->monotonic())->toBe($time);
    expect($cache->resolve('example.test', 'key'))->toBe('example.test:key')
        ->and($resolver->calls)->toBe(4)
        ->and($cache->resolve('example.test', 'third'))->toBe('example.test:third')
        ->and($cache->resolve('example.test', 'missing'))->toBeNull()
        ->and($resolver->calls)->toBe(6);
});

it('preserves unfolded header lines and repeated header order', function (): void {
    $raw = "Subject: one\r\n\ttwo\r\nX-Trace: a\r\nX-Trace: b";
    $bag = (new HeaderParser())->parse($raw);
    expect($bag->rawLines())->toBe(DkimHeaderTools::unfoldLines($raw))
        ->and($bag->first('subject'))->toBe('one two')
        ->and($bag->all('X-Trace'))->toBe(['a', 'b']);
});

it('retains public attachment read bounds for data and changing local files', function (): void {
    expect(EmailAttachment::fromData('abc', 'x.txt')->readContent())->toBe('abc');
    $file = tempnam(sys_get_temp_dir(), 'tb-attachment-contract-');
    Assert::assertIsString($file);

    try {
        file_put_contents($file, 'abc');
        $attachment = EmailAttachment::fromPath($file, 'x.txt', 3);
        expect($attachment->readContent())->toBe('abc');
        file_put_contents($file, 'abcd');
        expect(fn() => $attachment->readContent())->toThrow(AttachmentException::class);
    } finally {
        unlink($file);
    }
});

it('records email spy traffic without replacing the underlying delivery result', function (): void {
    $failure = CommunicationResult::failure('delivery rejected');
    $fake = (new FakeEmailTransport())->pushResult($failure);
    $spy = new SpyEmailTransport($fake);
    $message = EmailMessage::new()->from('sender@example.test')->to('recipient@example.test')->subject('Spy')->text('body');
    expect($spy->send($message))->toBe($failure)
        ->and($spy->sentMessages())->toBe([$message])
        ->and($fake->sentMessages())->toBe([$message]);
});

it('verifies signed payload bytes and rejects tampering', function (): void {
    $signer = new HmacSha256Signer('contract-key');
    $verifier = new SignatureVerifier($signer);
    $signature = $signer->sign('payload');
    expect($verifier->verify('payload', $signature))->toBeTrue()
        ->and($verifier->verify('payload!', $signature))->toBeFalse();
});

it('normalizes native transfer statistics without inventing absent measurements', function (): void {
    $stats = HttpTransferStats::fromCurlInfo([
        'total_time' => 0.125,
        'connect_time' => 0.01,
        'primary_ip' => '203.0.113.1',
        'http_version' => CURL_HTTP_VERSION_2_0,
        'size_download' => 12.0,
    ]);
    expect($stats->totalTimeMs)->toBe(125)
        ->and($stats->connectTimeMs)->toBe(10)
        ->and($stats->dnsTimeMs)->toBeNull()
        ->and($stats->primaryIp)->toBe('203.0.113.1')
        ->and($stats->httpVersion)->toBe('2')
        ->and($stats->downloadedBytes)->toBe(12);
});

it('never retries a failed attempt under the explicit no-retry policy', function (): void {
    $decision = (new NoRetryPolicy())->decide(new RetryContext(1, CommunicationResult::failure('unavailable')));
    expect($decision->retry)->toBeFalse()
        ->and($decision->delayMs)->toBe(0);
});
