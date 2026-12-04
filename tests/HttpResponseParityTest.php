<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Http\Concurrent\CurlMultiTransport;
use Infocyph\TalkingBytes\Http\Cookie\CookieJar;
use Infocyph\TalkingBytes\Http\HttpClient;
use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\Testing\SpyHttpTransport;
use Infocyph\TalkingBytes\Http\Transport\CurlTransport;
use Infocyph\TalkingBytes\Http\HttpResponse;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Fixtures/filesystem.php';

final class HttpResponseParityServer
{
    /** @param array<int, resource|null> $pipes */
    private function __construct(
        private mixed $process,
        private array $pipes,
        public int $port,
    ) {}

    public function __destruct()
    {
        $this->stop();
    }

    /** @throws \RuntimeException */
    public static function start(): self
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/http-response-server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start HTTP response fixture.');
        }

        $pipes = array_values($pipes);
        if (is_resource($pipes[0] ?? null)) {
            fclose($pipes[0]);
            $pipes[0] = null;
        }

        $readyPipe = $pipes[1] ?? null;
        if (!is_resource($readyPipe)) {
            proc_terminate($process);
            proc_close($process);

            throw new RuntimeException('HTTP response fixture readiness pipe is unavailable.');
        }

        $pipes[1] = null;
        $readyPayload = self::readReadyPayload($process, $readyPipe);
        fclose($readyPipe);

        $decoded = is_string($readyPayload) ? talkingBytesFixtureJsonArray(json_decode($readyPayload, true)) : null;
        $port = talkingBytesFixturePort($decoded['port'] ?? null);
        if ($port === null) {
            self::failStartup($process, $pipes);
        }

        return new self($process, $pipes, $port);
    }

    /**
     * @param resource $process
     * @param array<int, resource|null> $pipes
     *
     * @throws \RuntimeException
     */
    private static function failStartup(mixed $process, array $pipes): never
    {
        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process);
        }

        $error = '';
        $errorPipe = $pipes[2] ?? null;
        if (is_resource($errorPipe)) {
            stream_set_blocking($errorPipe, false);
            $error = trim((string) stream_get_contents($errorPipe));
            fclose($errorPipe);
        }
        proc_close($process);

        throw new RuntimeException(
            $error === ''
                ? 'HTTP response fixture did not become ready.'
                : 'HTTP response fixture failed: ' . $error,
        );
    }

    /** @param resource $process
     * @param resource $pipe
     */
    private static function readReadyPayload(mixed $process, mixed $pipe): ?string
    {
        stream_set_blocking($pipe, false);
        $readyPayload = null;
        $deadline = microtime(true) + 15.0;
        while (microtime(true) < $deadline) {
            $line = fgets($pipe);
            if (is_string($line) && trim($line) !== '') {
                $readyPayload = trim($line);

                break;
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }

            usleep(10_000);
        }
        return $readyPayload;
    }

    public function stop(): void
    {
        foreach ([1, 2] as $index) {
            $pipe = $this->pipes[$index] ?? null;
            $this->pipes[$index] = null;
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                proc_terminate($this->process);
            }
            proc_close($this->process);
            $this->process = null;
        }

    }
}

function talkingBytesParityBody(mixed $response): string
{
    Assert::assertInstanceOf(HttpResponse::class, $response);

    return $response->body;
}

it('discards early hints headers and cookies when the final response has no fields', function (): void {
    $server = HttpResponseParityServer::start();

    try {
        $base = sprintf('http://127.0.0.1:%d', $server->port);
        $client = HttpClient::using(new CurlTransport())->withCookieJar(new CookieJar());
        $single = $client->get($base . '/early-hints-empty-final');
        $multi = (new CurlMultiTransport())->sendMany([
            'request' => HttpRequest::get($base . '/early-hints-empty-final'),
        ])->get('request');

        foreach ([$single, $multi] as $result) {
            expect($result?->successful)->toBeTrue()
                ->and($result?->statusCode)->toBe(204);
            Assert::assertNotNull($result);
            $response = $result->response;
            Assert::assertInstanceOf(HttpResponse::class, $response);
            expect($response->headers)->toBe([]);
        }

        $echo = $client->get($base . '/cookie-echo');
        expect($echo->successful)->toBeTrue()
            ->and(talkingBytesParityBody($echo->response))->toBe('');
    } finally {
        $server->stop();
    }
});

it('accepts valid bodyless responses and follows empty redirects', function (): void {
    $server = HttpResponseParityServer::start();

    try {
        $base = sprintf('http://127.0.0.1:%d', $server->port);
        $transport = new CurlTransport();

        foreach ([['/zero', 200], ['/204', 204], ['/304', 304]] as [$path, $status]) {
            $result = $transport->send(HttpRequest::get($base . $path));
            expect($result->successful)->toBeTrue();
            expect($result->statusCode)->toBe($status);
            expect(talkingBytesParityBody($result->response))->toBe('');

            $multi = (new CurlMultiTransport())->sendMany([
                'request' => HttpRequest::get($base . $path),
            ])->get('request');
            expect($multi?->successful)->toBeTrue();
            expect($multi?->statusCode)->toBe($status);
            expect(talkingBytesParityBody($multi?->response))->toBe('');
        }

        $redirected = $transport->send(
            HttpRequest::get($base . '/redirect')->followRedirects(),
        );
        expect($redirected->successful)->toBeTrue();
        expect($redirected->statusCode)->toBe(200);
        expect(talkingBytesParityBody($redirected->response))->toBe('');
    } finally {
        $server->stop();
    }
});

it('preserves existing download targets on HTTP failure', function (): void {
    $server = HttpResponseParityServer::start();
    $target = sys_get_temp_dir() . '/tb-http-existing-' . bin2hex(random_bytes(6)) . '.txt';
    file_put_contents($target, 'existing');

    try {
        $base = sprintf('http://127.0.0.1:%d', $server->port);

        $buffered = (new CurlTransport())->send(
            HttpRequest::get($base . '/error')->downloadTo($target),
        );
        expect($buffered->successful)->toBeFalse();
        expect(file_get_contents($target))->toBe('existing');

        $streamed = (new CurlTransport())->send(
            HttpRequest::get($base . '/error')->streamDownloadTo($target),
        );
        expect($streamed->successful)->toBeFalse();
        expect(file_get_contents($target))->toBe('existing');
    } finally {
        if (is_file($target)) {
            unlink($target);
        }
        $server->stop();
    }
});


it('publishes buffered downloads only after the redirect transaction succeeds', function (): void {
    $server = HttpResponseParityServer::start();
    $directory = sys_get_temp_dir() . '/tb-http-download-chain-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700, true);
    $target = $directory . '/artifact.txt';

    try {
        $base = sprintf('http://127.0.0.1:%d', $server->port);
        $transport = new CurlTransport();

        file_put_contents($target, 'KEEP-ORIGINAL');
        $failed = $transport->send(
            HttpRequest::get($base . '/download-redirect-error')
                ->downloadTo($target)
                ->followRedirects(),
        );
        expect($failed->successful)->toBeFalse()
            ->and(file_get_contents($target))->toBe('KEEP-ORIGINAL');

        $truncated = $transport->send(
            HttpRequest::get($base . '/download-redirect-truncated')
                ->downloadTo($target)
                ->followRedirects(),
        );
        expect($truncated->successful)->toBeFalse()
            ->and(file_get_contents($target))->toBe('KEEP-ORIGINAL');

        $looped = $transport->send(
            HttpRequest::get($base . '/download-loop')
                ->downloadTo($target)
                ->followRedirects(),
        );
        expect($looped->successful)->toBeFalse()
            ->and(file_get_contents($target))->toBe('KEEP-ORIGINAL');

        $blocked = $transport->send(
            HttpRequest::get($base . '/download-blocked')
                ->blockHosts(['localhost'])
                ->downloadTo($target)
                ->followRedirects(),
        );
        expect($blocked->successful)->toBeFalse()
            ->and(file_get_contents($target))->toBe('KEEP-ORIGINAL');

        unlink($target);
        $missingTarget = $transport->send(
            HttpRequest::get($base . '/download-redirect-error')
                ->downloadTo($target)
                ->followRedirects(),
        );
        expect($missingTarget->successful)->toBeFalse()
            ->and(is_file($target))->toBeFalse();

        $success = $transport->send(
            HttpRequest::get($base . '/download-redirect-success')
                ->downloadTo($target)
                ->followRedirects(),
        );
        expect($success->successful)->toBeTrue()
            ->and(file_get_contents($target))->toBe('FINAL-BODY')
            ->and(talkingBytesFixtureGlob($directory . '/tb-http-download-*'))->toBe([]);
    } finally {
        foreach (talkingBytesFixtureGlob($directory . '/*') as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
        $server->stop();
    }
});

it('preserves cookie provenance through supported native transport decoration', function (): void {
    $server = HttpResponseParityServer::start();

    try {
        $base = sprintf('http://127.0.0.1:%d', $server->port);

        foreach ([
            new CurlTransport(),
            new SpyHttpTransport(new CurlTransport()),
        ] as $transport) {
            $jar = new CookieJar();
            $client = HttpClient::using($transport)->withCookieJar($jar);

            $chain = $client->send(
                HttpRequest::get($base . '/cookie-chain-start')->followRedirects(),
            );
            expect($chain->successful)->toBeTrue()
                ->and(talkingBytesParityBody($chain->response))->toContain('origin_cookie=origin-value')
                ->and(talkingBytesParityBody($chain->response))->not->toContain('target_cookie=target-value');

            $targetEcho = $client->get(sprintf('http://localhost:%d/cookie-echo', $server->port));
            expect($targetEcho->successful)->toBeTrue()
                ->and(talkingBytesParityBody($targetEcho->response))->toContain('target_cookie=target-value')
                ->and(talkingBytesParityBody($targetEcho->response))->not->toContain('origin_cookie=origin-value');
        }
    } finally {
        $server->stop();
    }
});


it('sends no upload bytes after a 303 redirect converts the request to GET', function (): void {
    $server = HttpResponseParityServer::start();

    try {
        $base = sprintf('http://127.0.0.1:%d', $server->port);
        $transport = new CurlTransport();

        foreach (['/upload-303', '/upload-cross-303'] as $path) {
            $stream = fopen('php://temp', 'w+b');
            Assert::assertIsResource($stream);
            fwrite($stream, 'audit-sentinel');
            rewind($stream);

            $result = $transport->send(
                HttpRequest::post($base . $path)
                    ->uploadFromStream($stream, 14)
                    ->followRedirects(),
            );

            expect($result->successful)->toBeTrue()
                ->and(talkingBytesParityBody($result->response))->toBe('GET:')
                ->and(ftell($stream))->toBeInt();

            fclose($stream);
        }
    } finally {
        $server->stop();
    }
});
