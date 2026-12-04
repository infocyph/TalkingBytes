<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\Body\MultipartBody;
use Infocyph\TalkingBytes\Http\Internal\CurlHandleConfigurator;
use Infocyph\TalkingBytes\Http\Internal\ResponseBodyCollector;
use Infocyph\TalkingBytes\Http\Internal\ResponseHeaderCollector;
use PHPUnit\Framework\Assert;

it('streams download chunks to a temp file and finalizes atomically', function (): void {
    $target = sys_get_temp_dir() . '/tb-http-stream-' . bin2hex(random_bytes(6)) . '.txt';
    $request = HttpRequest::get('https://example.com')->streamDownloadTo($target);
    $collector = new ResponseBodyCollector($request);

    expect($collector->collect('hello '))->toBe(6);
    expect($collector->collect('world'))->toBe(5);
    expect($collector->finalize())->toBeNull();
    expect($collector->responseBody())->toBe('');
    expect(is_file($target))->toBeFalse();
    expect($collector->commit())->toBeNull();
    expect(file_get_contents($target))->toBe('hello world');

    if (is_file($target)) {
        unlink($target);
    }
});

it('keeps streamed download finalization idempotent', function (): void {
    $target = sys_get_temp_dir() . '/tb-http-stream-' . bin2hex(random_bytes(6)) . '.txt';
    $request = HttpRequest::get('https://example.com')->streamDownloadTo($target);
    $collector = new ResponseBodyCollector($request);

    expect($collector->collect('complete'))->toBe(8);
    expect($collector->finalize())->toBeNull();
    expect($collector->finalize())->toBeNull();
    expect($collector->collect('late'))->toBe(0);
    expect(is_file($target))->toBeFalse();
    expect($collector->commit())->toBeNull();
    expect($collector->commit())->toBeNull();
    expect(file_get_contents($target))->toBe('complete');

    if (is_file($target)) {
        unlink($target);
    }
});

it('enforces max download bytes during streamed download collection', function (): void {
    $target = sys_get_temp_dir() . '/tb-http-stream-' . bin2hex(random_bytes(6)) . '.txt';
    $request = HttpRequest::get('https://example.com')
        ->streamDownloadTo($target)
        ->maxDownloadBytes(3);
    $collector = new ResponseBodyCollector($request);

    expect($collector->collect('abcd'))->toBe(0);
    expect($collector->error())->toContain('max allowed bytes');
    expect($collector->finalize())->toContain('max allowed bytes');
    expect(is_file($target))->toBeFalse();
});

it('allows streamed download when size is exactly the configured max', function (): void {
    $target = sys_get_temp_dir() . '/tb-http-stream-' . bin2hex(random_bytes(6)) . '.txt';
    $request = HttpRequest::get('https://example.com')
        ->streamDownloadTo($target)
        ->maxDownloadBytes(11);
    $collector = new ResponseBodyCollector($request);

    expect($collector->collect('hello world'))->toBe(11);
    expect($collector->finalize())->toBeNull();
    expect(is_file($target))->toBeFalse();
    expect($collector->commit())->toBeNull();
    expect(file_get_contents($target))->toBe('hello world');

    if (is_file($target)) {
        unlink($target);
    }
});

it('enforces max response bytes for non-streaming collection', function (): void {
    $request = HttpRequest::get('https://example.com')->maxResponseBytes(5);
    $collector = new ResponseBodyCollector($request);

    expect($collector->collect('hello'))->toBe(5);
    expect($collector->collect('!'))->toBe(0);
    expect($collector->error())->toContain('max allowed bytes (5)');
});

it('configures upload from file and stream sources', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'tb-upload-');
    expect($path)->toBeString();
    file_put_contents($path, 'payload');

    $handle = curl_init();
    expect($handle)->toBeInstanceOf(CurlHandle::class);

    $request = HttpRequest::put('https://example.com/upload')->uploadFromFile($path);
    $resolved = (new CurlHandleConfigurator())->configure(
        $handle,
        $request,
        new ResponseHeaderCollector(),
        new ResponseBodyCollector($request),
    );

    expect($resolved->metadata['_upload_opened_by_configurator'] ?? null)->toBeTrue();
    expect(is_resource($resolved->metadata['_upload_handle'] ?? null))->toBeTrue();

    $upload = $resolved->metadata['_upload_handle'] ?? null;
    Assert::assertIsResource($upload);
    fclose($upload);
    unset($handle);
    if (is_file($path)) {
        unlink($path);
    }

    $stream = fopen('php://temp', 'r+');
    Assert::assertIsResource($stream);
    fwrite($stream, 'stream-payload');
    fseek($stream, 5);

    $streamHandle = curl_init();
    expect($streamHandle)->toBeInstanceOf(CurlHandle::class);

    $streamRequest = HttpRequest::put('https://example.com/upload')->uploadFromStream($stream, 14);
    $resolvedStream = (new CurlHandleConfigurator())->configure(
        $streamHandle,
        $streamRequest,
        new ResponseHeaderCollector(),
        new ResponseBodyCollector($streamRequest),
    );

    expect($resolvedStream->metadata['_upload_opened_by_configurator'] ?? null)->toBeFalse();
    expect($resolvedStream->metadata['_upload_handle'] ?? null)->toBe($stream);
    expect(ftell($stream))->toBe(5);

    unset($streamHandle);
    fclose($stream);
});

it('rejects combining upload source with regular request body', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'tb-upload-');
    expect($path)->toBeString();
    file_put_contents($path, 'payload');

    $request = HttpRequest::post('https://example.com/upload')
        ->uploadFromFile($path)
        ->raw('body');

    $handle = curl_init();
    expect($handle)->toBeInstanceOf(CurlHandle::class);

    expect(
        fn(): HttpRequest => (new CurlHandleConfigurator())->configure(
            $handle,
            $request,
            new ResponseHeaderCollector(),
            new ResponseBodyCollector($request),
        ),
    )->toThrow(InvalidArgumentException::class, 'cannot combine uploadFromFile/uploadFromStream');

    unset($handle);
    if (is_file($path)) {
        unlink($path);
    }
});

it('enforces max upload bytes for file and stream uploads', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'tb-upload-');
    expect($path)->toBeString();
    file_put_contents($path, str_repeat('a', 8));

    $handle = curl_init();
    expect($handle)->toBeInstanceOf(CurlHandle::class);

    $request = HttpRequest::put('https://example.com/upload')
        ->uploadFromFile($path)
        ->maxUploadBytes(4);

    expect(
        fn(): HttpRequest => (new CurlHandleConfigurator())->configure(
            $handle,
            $request,
            new ResponseHeaderCollector(),
            new ResponseBodyCollector($request),
        ),
    )->toThrow(InvalidArgumentException::class, 'max upload bytes');

    unset($handle);
    if (is_file($path)) {
        unlink($path);
    }

    $stream = fopen('php://temp', 'r+');
    Assert::assertIsResource($stream);
    fwrite($stream, 'stream-data');
    rewind($stream);

    $streamHandle = curl_init();
    expect($streamHandle)->toBeInstanceOf(CurlHandle::class);

    $streamRequest = HttpRequest::put('https://example.com/upload')
        ->uploadFromStream($stream, 10)
        ->maxUploadBytes(4);

    expect(
        fn(): HttpRequest => (new CurlHandleConfigurator())->configure(
            $streamHandle,
            $streamRequest,
            new ResponseHeaderCollector(),
            new ResponseBodyCollector($streamRequest),
        ),
    )->toThrow(InvalidArgumentException::class, 'max upload bytes');

    unset($streamHandle);
    fclose($stream);
});

it('restores caller-owned multipart stream positions after spooling', function (): void {
    $stream = fopen('php://temp', 'w+b');
    Assert::assertIsResource($stream);
    fwrite($stream, 'prefix-payload');
    fseek($stream, 7);

    $prepared = MultipartBody::new()
        ->addStream('file', $stream, 'payload.txt', knownSize: 7)
        ->prepareCurlPayload(64);

    expect(ftell($stream))->toBe(7);

    foreach ($prepared['temporaryPaths'] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    fclose($stream);
});


it('aborts streamed downloads without publishing partial files', function (): void {
    $target = sys_get_temp_dir() . '/tb-http-stream-' . bin2hex(random_bytes(6)) . '.txt';
    $request = HttpRequest::get('https://example.com')->streamDownloadTo($target);
    $collector = new ResponseBodyCollector($request);

    expect($collector->collect('partial'))->toBe(7);
    $collector->abort();

    expect(is_file($target))->toBeFalse();
    expect($collector->collect('late'))->toBe(0);
});


it('can abort a finalized stream without publishing or replacing the target', function (): void {
    $target = sys_get_temp_dir() . '/tb-http-stream-' . bin2hex(random_bytes(6)) . '.txt';
    file_put_contents($target, 'existing');

    $request = HttpRequest::get('https://example.com')->streamDownloadTo($target);
    $collector = new ResponseBodyCollector($request);

    expect($collector->collect('replacement'))->toBe(11);
    expect($collector->finalize())->toBeNull();

    $collector->abort();

    expect(file_get_contents($target))->toBe('existing');

    unlink($target);
});


it('drops upload state when redirects convert requests to GET', function (): void {
    $stream = fopen('php://temp', 'w+b');
    Assert::assertIsResource($stream);
    fwrite($stream, 'payload');
    rewind($stream);

    foreach ([301, 302, 303] as $status) {
        $redirected = HttpRequest::post('https://example.com/upload')
            ->uploadFromStream($stream, 7)
            ->headers([
                'Content-Type' => 'application/octet-stream',
                'Content-Length' => '7',
                'Transfer-Encoding' => 'identity',
                'Expect' => '100-continue',
            ])
            ->redirectedTo('https://example.com/final', $status, true);

        expect($redirected->method->value)->toBe('GET')
            ->and($redirected->metadata)->not->toHaveKeys([
                'upload_stream',
                'upload_file_path',
                'upload_size',
                'upload_offset',
            ])
            ->and($redirected->headers->get('Content-Type'))->toBeNull()
            ->and($redirected->headers->get('Content-Length'))->toBeNull()
            ->and($redirected->headers->get('Transfer-Encoding'))->toBeNull()
            ->and($redirected->headers->get('Expect'))->toBeNull();
    }

    fclose($stream);
});

it('preserves repeatable upload state for 307 and 308 redirects', function (): void {
    $stream = fopen('php://temp', 'w+b');
    Assert::assertIsResource($stream);
    fwrite($stream, 'payload');
    rewind($stream);

    foreach ([307, 308] as $status) {
        $redirected = HttpRequest::put('https://example.com/upload')
            ->uploadFromStream($stream, 7)
            ->redirectedTo('https://example.com/final', $status, true);

        expect($redirected->method->value)->toBe('PUT')
            ->and($redirected->metadata['upload_stream'] ?? null)->toBe($stream)
            ->and($redirected->metadata['upload_size'] ?? null)->toBe(7);
    }

    fclose($stream);
});


it('enforces aggregate HTTP response header byte budgets', function (): void {
    $collector = new ResponseHeaderCollector(maxBytes: 32);

    expect($collector->collect("HTTP/1.1 200 OK\r\n"))->toBe(17);
    expect($collector->collect("X-Long: 1234567890\r\n"))->toBe(0);
    expect($collector->error())->toContain('max allowed bytes (32)');
});

it('enforces aggregate HTTP response header field-count budgets', function (): void {
    $collector = new ResponseHeaderCollector(maxFields: 1);

    expect($collector->collect("HTTP/1.1 200 OK\r\n"))->toBe(17);
    expect($collector->collect("X-One: 1\r\n"))->toBe(10);
    expect($collector->collect("X-Two: 2\r\n"))->toBe(0);
    expect($collector->error())->toContain('max allowed fields (1)');
});

it('counts response header budgets across interim and final header blocks', function (): void {
    $collector = new ResponseHeaderCollector(maxFields: 1);

    $collector->collect("HTTP/1.1 100 Continue\r\n");
    $collector->collect("X-Interim: 1\r\n");
    $collector->collect("\r\n");
    $collector->collect("HTTP/1.1 200 OK\r\n");

    expect($collector->collect("X-Final: 1\r\n"))->toBe(0)
        ->and($collector->error())->toContain('max allowed fields (1)');
});

it('replaces informational headers with an empty final response block', function (): void {
    $collector = new ResponseHeaderCollector();
    foreach ([
        "HTTP/1.1 103 Early Hints\r\n",
        "Link: </early.css>; rel=preload\r\n",
        "Set-Cookie: interim=untrusted\r\n",
        "\r\n",
        "HTTP/1.1 204 No Content\r\n",
        "\r\n",
    ] as $line) {
        expect($collector->collect($line))->toBe(strlen($line));
    }

    expect($collector->statusCode())->toBe(204)
        ->and($collector->headers())->toBe([])
        ->and($collector->error())->toBeNull();
});
