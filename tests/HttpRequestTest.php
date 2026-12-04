<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Http\HttpClient;
use Infocyph\TalkingBytes\Http\HttpClientConfig;
use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\Options\CurlOptions;
use Infocyph\TalkingBytes\Http\Support\HeaderBag;
use Infocyph\TalkingBytes\Http\Transport\CurlTransport;

it('builds http request with query and auth', function (): void {
    $request = HttpRequest::post('https://example.com/orders')
        ->query('page', 2)
        ->json(['order_id' => 1001])
        ->withBearerToken('token123')
        ->header('Accept', 'application/json');

    $resolved = $request->applyAuthenticators();

    expect($resolved->buildUrl())->toBe('https://example.com/orders?page=2');
    expect($resolved->headers->get('Authorization'))->toBe('Bearer token123');
    expect($resolved->headers->get('Accept'))->toBe('application/json');
});

it('merges existing query string with request query params and normalizes booleans', function (): void {
    $request = HttpRequest::get('https://example.com/orders?active=1&sort=asc')
        ->queries([
            'active' => false,
            'page' => 2,
            'debug' => true,
        ])
        ->withoutQuery('sort');

    expect($request->buildUrl())->toBe('https://example.com/orders?active=0&page=2&debug=1');
});

it('builds http client from config defaults', function (): void {
    $client = HttpClient::fromConfig(HttpClientConfig::fromArray([
        'timeoutSeconds' => 15,
        'connectTimeoutSeconds' => 5,
        'followRedirects' => true,
        'maxRedirects' => 3,
        'defaultHeaders' => [
            'X-App' => 'TalkingBytes',
        ],
        'userAgent' => 'TalkingBytes/1.0',
    ]));

    $request = HttpRequest::get('https://example.com');
    $method = new ReflectionMethod($client, 'applyDefaults');
    /** @var HttpRequest $defaulted */
    $defaulted = $method->invoke($client, $request);

    expect($defaulted->options->timeoutSeconds)->toBe(15);
    expect($defaulted->options->connectTimeoutSeconds)->toBe(5);
    expect($defaulted->options->followRedirects)->toBeTrue();
    expect($defaulted->options->maxRedirects)->toBe(3);
    expect($defaulted->headers->get('X-App'))->toBe('TalkingBytes');
    expect($defaulted->options->userAgent)->toBe('TalkingBytes/1.0');
});

it('preserves request semantics when client defaults require no changes', function (): void {
    $client = HttpClient::curl();
    $request = HttpRequest::get('https://example.com');
    $method = new ReflectionMethod($client, 'applyDefaults');

    /** @var HttpRequest $defaulted */
    $defaulted = $method->invoke($client, $request);
    expect($defaulted->buildUrl())->toBe($request->buildUrl());
    expect($request->applyAuthenticators())->toBe($request);
});

it('keeps explicit request options authoritative over client defaults', function (): void {
    $client = HttpClient::fromConfig(new HttpClientConfig(
        timeoutSeconds: 15,
        connectTimeoutSeconds: 5,
        followRedirects: true,
        maxRedirects: 3,
        userAgent: 'TalkingBytes/1.0',
        defaultHeaders: ['X-App' => 'TalkingBytes'],
    ));
    $request = HttpRequest::get('https://example.com')
        ->timeout(2)
        ->connectTimeout(2);
    $method = new ReflectionMethod($client, 'applyDefaults');
    /** @var HttpRequest $defaulted */
    $defaulted = $method->invoke($client, $request);

    expect($defaulted->options->timeoutSeconds)->toBe(2);
    expect($defaulted->options->connectTimeoutSeconds)->toBe(2);
    expect($defaulted->options->followRedirects)->toBeTrue();
    expect($defaulted->headers->get('X-App'))->toBe('TalkingBytes');
});

it('validates http client config values', function (): void {
    expect(fn() => HttpClientConfig::fromArray([
        'timeoutSeconds' => 0,
    ]))->toThrow(InvalidArgumentException::class, 'timeoutSeconds must be greater than 0');

    expect(fn() => HttpClientConfig::fromArray([
        'connectTimeoutSeconds' => -1,
    ]))->toThrow(InvalidArgumentException::class, 'connectTimeoutSeconds must be greater than 0');

    expect(fn() => HttpClientConfig::fromArray([
        'maxRedirects' => -1,
    ]))->toThrow(InvalidArgumentException::class, 'maxRedirects must be greater than or equal to 0');

    expect(fn() => HttpClientConfig::fromArray([
        'defaultHeaders' => ['Bad Header' => 'x'],
    ]))->toThrow(InvalidArgumentException::class, 'Invalid HTTP header name');
});

it('keeps redirects disabled by default', function (): void {
    $request = HttpRequest::get('https://example.com');

    expect($request->options->followRedirects)->toBeFalse();
});

it('validates curl options upfront', function (): void {
    expect(fn() => new CurlOptions(timeoutSeconds: 0))
        ->toThrow(InvalidArgumentException::class, 'timeoutSeconds must be greater than 0');

    expect(fn() => new CurlOptions(connectTimeoutSeconds: 0))
        ->toThrow(InvalidArgumentException::class, 'connectTimeoutSeconds must be greater than 0');

    expect(fn() => new CurlOptions(maxRedirects: -1))
        ->toThrow(InvalidArgumentException::class, 'maxRedirects must be greater than or equal to 0');

    expect(fn() => new CurlOptions(maxResponseBytes: 0))
        ->toThrow(InvalidArgumentException::class, 'maxResponseBytes must be greater than 0');

    expect(fn() => new CurlOptions(proxy: ''))
        ->toThrow(InvalidArgumentException::class, 'proxy must not be empty');

    expect(fn() => new CurlOptions(proxy: '127.0.0.1:8080'))
        ->toThrow(InvalidArgumentException::class, 'proxy must include a scheme');

    expect(fn() => new CurlOptions(caBundle: '/path/that/does/not/exist.pem'))
        ->toThrow(InvalidArgumentException::class, 'caBundle must point to a readable file');

    expect(fn() => new CurlOptions(clientCertificate: '/missing-cert.pem'))
        ->toThrow(InvalidArgumentException::class, 'clientCertificate must point to a readable file');

    expect(fn() => new CurlOptions(userAgent: "TalkingBytes\r\nX-Injected: yes"))
        ->toThrow(InvalidArgumentException::class, 'userAgent contains control characters');

    expect(fn() => new CurlOptions(proxyAuth: 'missing-separator'))
        ->toThrow(InvalidArgumentException::class, 'username:password');

    expect(fn() => HttpRequest::get('https://example.com')->proxyAuth('bad:name', 'secret'))
        ->toThrow(InvalidArgumentException::class, 'Proxy credentials are invalid');
});


it('propagates configured response header budgets to requests', function (): void {
    $client = HttpClient::fromConfig(HttpClientConfig::fromArray([
        'maxResponseHeaderBytes' => '4096',
        'maxResponseHeaderCount' => 64,
    ]));
    $method = new ReflectionMethod($client, 'applyDefaults');
    /** @var HttpRequest $request */
    $request = $method->invoke($client, HttpRequest::get('https://example.com'));

    expect($request->options->maxResponseHeaderBytes)->toBe(4096)
        ->and($request->options->maxResponseHeaderCount)->toBe(64);
});

it('keeps existing positional HTTP option and config arguments stable', function (): void {
    $options = new CurlOptions(
        11,
        12,
        true,
        4,
        null,
        null,
        true,
        true,
        null,
        null,
        null,
        null,
        'Agent/1',
        null,
        null,
        1000,
        2000,
        3000,
        CURL_HTTP_VERSION_2_0,
    );

    expect($options->maxResponseBytes)->toBe(1000)
        ->and($options->maxDownloadBytes)->toBe(2000)
        ->and($options->maxUploadBytes)->toBe(3000)
        ->and($options->httpVersion)->toBe(CURL_HTTP_VERSION_2_0)
        ->and($options->maxResponseHeaderBytes)->toBeNull();

    $config = new HttpClientConfig(
        11,
        12,
        true,
        4,
        true,
        true,
        null,
        null,
        null,
        null,
        'Agent/1',
        1000,
        ['X-App' => 'TalkingBytes'],
    );

    expect($config->maxResponseBytes)->toBe(1000)
        ->and($config->defaultHeaders)->toBe(['X-App' => 'TalkingBytes'])
        ->and($config->maxResponseHeaderBytes)->toBeNull();
});

it('validates response header budgets upfront', function (): void {
    expect(fn() => new CurlOptions(maxResponseHeaderBytes: 0))
        ->toThrow(InvalidArgumentException::class, 'maxResponseHeaderBytes must be greater than 0');

    expect(fn() => new CurlOptions(maxResponseHeaderCount: 0))
        ->toThrow(InvalidArgumentException::class, 'maxResponseHeaderCount must be greater than 0');
});

it('validates immutable header replacements at the constructor boundary', function (): void {
    $original = new HeaderBag(['X-First' => 'original', 'X-Last' => 'last']);
    $updated = $original->with(' x-FIRST ', ['one', 'two']);

    expect($original->all())->toBe(['X-First' => 'original', 'X-Last' => 'last'])
        ->and($updated->all())->toBe(['X-First' => ['one', 'two'], 'X-Last' => 'last'])
        ->and($updated->toCurlHeaders())->toBe(['X-First: one', 'X-First: two', 'X-Last: last']);

    expect(fn() => $original->with('Bad Header', 'value'))
        ->toThrow(InvalidArgumentException::class, 'Invalid HTTP header name');
    expect(fn() => $original->with('X-First', "value\r\nX-Injected: yes"))
        ->toThrow(InvalidArgumentException::class, 'HTTP header value must not contain CRLF');
    expect(fn() => $original->with('X-First', ['valid', "bad\x00value"]))
        ->toThrow(InvalidArgumentException::class, 'HTTP header value contains invalid control characters');
});
