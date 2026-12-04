<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Auth\AuthenticatorInterface;
use Infocyph\TalkingBytes\Core\Event\CommunicationEventBus;
use Infocyph\TalkingBytes\Core\Event\CallableEventDispatcher;
use Infocyph\TalkingBytes\Http\Concurrent\CurlMultiTransport;
use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\Internal\CurlHandleConfigurator;
use Infocyph\TalkingBytes\Http\Internal\RedirectResolver;
use Infocyph\TalkingBytes\Http\Internal\RequestSecurityGuard;
use Infocyph\TalkingBytes\Http\Internal\ResponseBodyCollector;
use Infocyph\TalkingBytes\Http\Internal\ResponseHeaderCollector;
use Infocyph\TalkingBytes\Http\Support\HttpRedactor;
use Infocyph\TalkingBytes\Http\Transport\CurlTransport;
use PHPUnit\Framework\Assert;

it('redacts sensitive http headers and query parameters', function (): void {
    $redactedHeaders = HttpRedactor::redactHeaders([
        'Authorization' => 'Bearer super-secret',
        'authorization' => 'Bearer lower',
        'X-API-Key' => 'top-secret',
        'X-Auth-Token' => 'secret-token',
        'Set-Cookie' => 'session=abc',
        'Accept' => 'application/json',
    ]);

    expect($redactedHeaders['Authorization'])->toBe('[REDACTED]');
    expect($redactedHeaders['authorization'])->toBe('[REDACTED]');
    expect($redactedHeaders['X-API-Key'])->toBe('[REDACTED]');
    expect($redactedHeaders['X-Auth-Token'])->toBe('[REDACTED]');
    expect($redactedHeaders['Set-Cookie'])->toBe('[REDACTED]');
    expect($redactedHeaders['Accept'])->toBe('application/json');

    $url = HttpRedactor::redactUrl('https://api.example.test/orders?api_key=abc&token=xyz&client_secret=s3cr3t&signature=sig&refresh_token=rt&page=2');
    expect($url)->toContain('api_key=%5BREDACTED%5D');
    expect($url)->toContain('token=%5BREDACTED%5D');
    expect($url)->toContain('client_secret=%5BREDACTED%5D');
    expect($url)->toContain('signature=%5BREDACTED%5D');
    expect($url)->toContain('refresh_token=%5BREDACTED%5D');
    expect($url)->toContain('page=2');
});


it('rejects malformed explicit HTTP host and private-network policies rather than disabling protection', function (): void {
    $invalid = [
        ['security_allow_hosts' => 'api.example.test'],
        ['security_allow_hosts' => ['api.example.test', null]],
        ['security_allow_hosts' => ['']],
        ['security_block_hosts' => false],
        ['security_block_hosts' => ['example.test', 123]],
        ['security_block_hosts' => ['example.test/path']],
        ['security_block_private_networks' => 'false'],
        ['security_block_private_networks' => 1],
    ];

    foreach ($invalid as $metadata) {
        $request = HttpRequest::get('https://example.test')->metadata($metadata);
        expect(fn() => RequestSecurityGuard::assertAllowed($request))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(fn() => RequestSecurityGuard::assertAllowed(
        HttpRequest::get('https://example.test')->allowHosts([])->blockHosts([])->blockPrivateNetworks(false),
    ))->not->toThrow(InvalidArgumentException::class);
});

it('enforces host allow and block lists before sending request', function (): void {
    $transport = new CurlTransport();

    $blocked = $transport->send(
        HttpRequest::get('https://example.com')->blockHosts(['example.com']),
    );
    expect($blocked->successful)->toBeFalse();
    expect($blocked->error)->toContain('host is blocked');

    $notAllowed = $transport->send(
        HttpRequest::get('https://example.com')->allowHosts(['api.example.com']),
    );
    expect($notAllowed->successful)->toBeFalse();
    expect($notAllowed->error)->toContain('host is not allowed');
});

it('blocks private networks when configured', function (): void {
    $transport = new CurlTransport();

    $result = $transport->send(
        HttpRequest::get('http://127.0.0.1')->blockPrivateNetworks(),
    );

    expect($result->successful)->toBeFalse();
    expect($result->error)->toContain('private or reserved');
});

it('rejects surrounding URL whitespace before security inspection', function (): void {
    expect(fn() => HttpRequest::get(' http://127.0.0.1'))
        ->toThrow(InvalidArgumentException::class, 'surrounding whitespace');
});

it('canonicalizes a trailing root label in host block lists', function (): void {
    expect(fn() => RequestSecurityGuard::assertAllowed(
        HttpRequest::get('https://example.com./')->blockHosts(['example.com']),
    ))->toThrow(InvalidArgumentException::class, 'host is blocked');
});

it('blocks additional reserved host ranges when private network blocking is enabled', function (): void {
    $reservedUrls = [
        'http://0.0.0.0',
        'http://10.10.10.10',
        'http://172.16.5.4',
        'http://192.168.1.5',
        'http://169.254.1.20',
        'http://[::1]',
        'http://[fc00::1]',
        'http://[fe80::1]',
        'http://[::ffff:127.0.0.1]',
        'http://[::192.168.1.1]',
        'http://[64:ff9b::192.168.1.1]',
        'http://[64:ff9b:1::1]',
        'http://[2001::1]',
        'http://[2001:2::1]',
        'http://[2002:c0a8:101::1]',
        'http://[3fff::1]',
    ];

    foreach ($reservedUrls as $url) {
        expect(fn() => RequestSecurityGuard::assertAllowed(HttpRequest::get($url)->blockPrivateNetworks()))
            ->toThrow(InvalidArgumentException::class, 'private or reserved');
    }
});

it('applies security guard checks to redirect destinations as well', function (): void {
    $request = HttpRequest::get('https://example.com/redirect')
        ->blockPrivateNetworks();

    expect(
        fn() => RequestSecurityGuard::assertAllowed($request, 'http://127.0.0.1/internal'),
    )->toThrow(InvalidArgumentException::class, 'private or reserved');
});

it('dispatches http pool lifecycle events', function (): void {
    $events = [];
    $dispatcher = new CallableEventDispatcher(static function (string $event, array $payload) use (&$events): void {
        if (str_starts_with($event, 'http.pool.')) {
            $events[] = ['event' => $event, 'payload' => $payload];
        }
    });

    $pool = new CurlMultiTransport(events: $dispatcher);
    $result = $pool->sendMany([], 5);

    expect($result->results)->toBe([]);
    expect($events[0]['event'] ?? null)->toBe('http.pool.start');
    expect($events[1]['event'] ?? null)->toBe('http.pool.finish');
    expect($events[0]['payload']['max_concurrency'] ?? null)->toBe(5);
});

it('dispatches http request start and failure events for curl transport', function (): void {
    $events = [];
    $dispatcher = new CallableEventDispatcher(static function (string $event, array $payload) use (&$events): void {
        if (str_starts_with($event, 'http.request.')) {
            $events[] = ['event' => $event, 'payload' => $payload];
        }
    });

    $request = HttpRequest::get('http://127.0.0.1:1?token=secret&client_secret=very-secret')
        ->headers([
            'Authorization' => 'Bearer abc',
            'set-cookie' => 'session=abc',
            'Accept' => 'application/json',
        ])
        ->timeout(1)
        ->connectTimeout(1);

    $result = (new CurlTransport($dispatcher))->send($request);

    expect($result->successful)->toBeFalse();
    expect($events[0]['event'] ?? null)->toBe('http.request.start');
    expect($events[1]['event'] ?? null)->toBe('http.request.failed');
    expect($events[0]['payload']['url'] ?? null)->toContain('token=%5BREDACTED%5D');
    expect($events[0]['payload']['url'] ?? null)->toContain('client_secret=%5BREDACTED%5D');
    $headers = $events[0]['payload']['headers'] ?? null;
    Assert::assertIsArray($headers);
    expect($headers['Authorization'] ?? null)->toBe('[REDACTED]');
    expect($headers['Set-Cookie'] ?? null)->toBe('[REDACTED]');
});


it('tracks native and custom authentication fields for redirects and observability', function (): void {
    $prepared = HttpRequest::get('https://api.example.test/orders')
        ->withApiKeyHeader('X-Vendor-Credential', 'sentinel-header-secret')
        ->withApiKeyQuery('vendor_credential', 'sentinel-query-secret')
        ->prepareForTransport();

    expect(HttpRedactor::redactHeaders(
        $prepared->headers->all(),
        $prepared->sensitiveHeaderNames(),
    )['X-Vendor-Credential'] ?? null)->toBe('[REDACTED]');
    expect(HttpRedactor::redactUrl(
        $prepared->buildUrl(),
        $prepared->sensitiveQueryNames(),
    ))->not->toContain('sentinel-query-secret');

    $sameOrigin = $prepared->redirectedTo('https://api.example.test/next', 307, true)->prepareForTransport();
    expect($sameOrigin->headers->get('X-Vendor-Credential'))->toBe('sentinel-header-secret');

    $crossOrigin = $prepared->redirectedTo('https://other.example.test/next', 307, false)->prepareForTransport();
    expect($crossOrigin->headers->get('X-Vendor-Credential'))->toBeNull();
    expect($crossOrigin->authenticators)->toBe([]);
});

it('lets custom authenticators mark nonstandard credentials as sensitive', function (): void {
    $authenticator = new class implements AuthenticatorInterface
    {
        /** @throws \InvalidArgumentException */
        #[\Override]
        public function apply(HttpRequest $request): HttpRequest
        {
            return $request
                ->markSensitiveHeader('X-Custom-Credential')
                ->markSensitiveQuery('custom_credential')
                ->header('X-Custom-Credential', 'sentinel-custom-header')
                ->query('custom_credential', 'sentinel-custom-query');
        }
    };

    $prepared = HttpRequest::get('https://example.test')
        ->withAuthenticator($authenticator)
        ->prepareForTransport();

    expect(HttpRedactor::redactHeaders(
        $prepared->headers->all(),
        $prepared->sensitiveHeaderNames(),
    )['X-Custom-Credential'] ?? null)->toBe('[REDACTED]');
    expect(HttpRedactor::redactUrl(
        $prepared->buildUrl(),
        $prepared->sensitiveQueryNames(),
    ))->not->toContain('sentinel-custom-query');
    expect($prepared->redirectedTo('https://different.test/', 302, false)->headers->get('X-Custom-Credential'))->toBeNull();
});

it('redacts nested and dynamically named query credentials', function (): void {
    $url = HttpRedactor::redactUrl(
        'https://example.test/path?auth%5Btoken%5D=sentinel-nested&vendor_key=sentinel-vendor&page=2',
        ['vendor_key'],
    );

    expect($url)->not->toContain('sentinel-nested');
    expect($url)->not->toContain('sentinel-vendor');
    expect($url)->toContain('auth%5Btoken%5D=%5BREDACTED%5D');
    expect($url)->toContain('vendor_key=%5BREDACTED%5D');
    expect($url)->toContain('page=2');
});

it('rejects explicit proxies with strict private-network protection', function (): void {
    expect(fn() => RequestSecurityGuard::assertAllowed(
        HttpRequest::get('https://8.8.8.8')->proxy('http://127.0.0.1:8080')->blockPrivateNetworks(),
    ))->toThrow(InvalidArgumentException::class, 'cannot be combined with a remote proxy');
});


it('keeps accepted sensitive header names trackable at the configured boundary', function (): void {
    $acceptedName = str_repeat('A', 256);
    $secret = 'sentinel-boundary-secret';
    $prepared = HttpRequest::get('https://api.example.test/orders')
        ->withApiKeyHeader($acceptedName, $secret)
        ->prepareForTransport();

    expect($prepared->sensitiveHeaderNames())->toContain(strtolower($acceptedName));
    $redacted = HttpRedactor::redactHeaders(
        $prepared->headers->all(),
        $prepared->sensitiveHeaderNames(),
    );
    expect(array_values($redacted))->toContain('[REDACTED]')
        ->and($redacted)->not->toContain($secret);

    $crossOrigin = $prepared->redirectedTo('https://other.example.test/orders', 307, false);
    expect($crossOrigin->headers->get($acceptedName))->toBeNull();

    $events = [];
    $dispatcher = new CallableEventDispatcher(static function (string $event, array $payload) use (&$events): void {
        if ($event === 'http.request.start') {
            $events[] = $payload;
        }
    });
    (new CurlTransport($dispatcher))->send(
        HttpRequest::get('http://127.0.0.1:1')
            ->withApiKeyHeader($acceptedName, $secret)
            ->connectTimeout(1)
            ->timeout(1),
    );
    $headers = $events[0]['headers'] ?? null;
    Assert::assertIsArray($headers);
    expect(array_values($headers))->toContain('[REDACTED]')
        ->and($headers)->not->toContain($secret);

    $rejectedName = str_repeat('B', 257);
    expect(fn() => HttpRequest::get('https://api.example.test/orders')
        ->withApiKeyHeader($rejectedName, $secret)
        ->prepareForTransport())
        ->toThrow(InvalidArgumentException::class, 'cannot exceed 256 bytes');
});


it('resolves RFC 3986 redirect references without changing path semantics', function (): void {
    $base = 'http://a/b/c/d;p?q';
    $vectors = [
        'g:h' => 'g:h',
        'g' => 'http://a/b/c/g',
        './g' => 'http://a/b/c/g',
        'g/' => 'http://a/b/c/g/',
        '/g' => 'http://a/g',
        '//g' => 'http://g',
        '?y' => 'http://a/b/c/d;p?y',
        'g?y' => 'http://a/b/c/g?y',
        '#s' => 'http://a/b/c/d;p?q#s',
        'g#s' => 'http://a/b/c/g#s',
        'g?y#s' => 'http://a/b/c/g?y#s',
        ';p' => 'http://a/b/c/;p',
        'g;x' => 'http://a/b/c/g;x',
        '.' => 'http://a/b/c/',
        './' => 'http://a/b/c/',
        '..' => 'http://a/b/',
        '../' => 'http://a/b/',
        '../g' => 'http://a/b/g',
        '../..' => 'http://a/',
        '../../g' => 'http://a/g',
        '../../../g' => 'http://a/g',
        '/./g' => 'http://a/g',
        '/../g' => 'http://a/g',
        'g/./h' => 'http://a/b/c/g/h',
        'g/../h' => 'http://a/b/c/h',
        'g?y/./x' => 'http://a/b/c/g?y/./x',
        'g#s/../x' => 'http://a/b/c/g#s/../x',
    ];

    foreach ($vectors as $reference => $expected) {
        expect(RedirectResolver::resolve($base, $reference))->toBe($expected);
    }
});

it('preserves repeated slashes trailing slashes and IPv6 authority on redirects', function (): void {
    expect(RedirectResolver::resolve(
        'https://[2606:4700:4700::1111]/a',
        '/b',
    ))->toBe('https://[2606:4700:4700::1111]/b');

    expect(RedirectResolver::resolve(
        'https://example.test/a',
        '/b//c/',
    ))->toBe('https://example.test/b//c/');
});

it('accepts public IPv6 literals under strict private-network protection', function (): void {
    $url = 'https://[2606:4700:4700::1111]/';
    $request = HttpRequest::get($url)->blockPrivateNetworks();

    expect(fn() => RequestSecurityGuard::assertAllowed($request))->not->toThrow(InvalidArgumentException::class)
        ->and(RequestSecurityGuard::pinnedResolution($request, $url))->toBeNull();
});

it('rejects hexadecimal IPv4-mapped private IPv6 literals', function (): void {
    expect(fn() => RequestSecurityGuard::assertAllowed(
        HttpRequest::get('http://[::ffff:7f00:1]/')->blockPrivateNetworks(),
    ))->toThrow(InvalidArgumentException::class, 'private or reserved');
});

it('applies strict admission to the same destination used for cURL pinning', function (): void {
    foreach (['http://127.0.0.1/', 'http://localhost/', 'http://[::ffff:7f00:1]/'] as $url) {
        $request = HttpRequest::get($url)->blockPrivateNetworks();
        expect(fn() => RequestSecurityGuard::pinnedResolution($request, $url))
            ->toThrow(InvalidArgumentException::class, 'private or reserved');
    }

    $url = 'https://8.8.8.8/';
    $request = HttpRequest::get($url)->blockPrivateNetworks();
    expect(RequestSecurityGuard::pinnedResolution($request, $url))->toBeNull();

    expect(fn() => RequestSecurityGuard::pinnedResolution($request->blockHosts(['8.8.8.8']), $url))
        ->toThrow(InvalidArgumentException::class, 'blocked');
    expect(fn() => RequestSecurityGuard::pinnedResolution($request->proxy('http://127.0.0.1:8080'), $url))
        ->toThrow(InvalidArgumentException::class, 'cannot be combined with a remote proxy');

    $url = 'https://example.test/';
    expect(RequestSecurityGuard::pinnedResolution(HttpRequest::get($url), $url))->toBeNull();
});

it('matches strict peers only to the admitted IP set and destination port', function (): void {
    $url = 'https://example.test:8443/path';
    $pin = 'example.test:8443:8.8.8.8,[2001:4860:4860::8888]';
    expect(RequestSecurityGuard::matchesPeer($url, $pin, '8.8.8.8', 8443))->toBeTrue()
        ->and(RequestSecurityGuard::matchesPeer($url, $pin, '2001:4860:4860:0:0:0:0:8888', 8443))->toBeTrue()
        ->and(RequestSecurityGuard::matchesPeer($url, $pin, '8.8.4.4', 8443))->toBeFalse()
        ->and(RequestSecurityGuard::matchesPeer($url, $pin, '8.8.8.8', 443))->toBeFalse()
        ->and(RequestSecurityGuard::matchesPeer($url, 'example.test:8443:127.0.0.1', '127.0.0.1', 8443))->toBeFalse()
        ->and(RequestSecurityGuard::matchesPeer('https://8.8.8.8', null, '::ffff:8.8.8.8', 443))->toBeTrue()
        ->and(RequestSecurityGuard::matchesPeer('https://example.test', null, '8.8.8.8', 443))->toBeFalse()
        ->and(RequestSecurityGuard::matchesPeer('https://[64:ff9b::192.168.1.1]', null, '64:ff9b::c0a8:101', 443))->toBeFalse();
});

it('rejects conflicting Host authority before strict network admission', function (): void {
    $request = HttpRequest::get('https://8.8.8.8')->blockPrivateNetworks();
    expect(fn() => RequestSecurityGuard::pinnedResolution($request->header('Host', 'other.example.test'), $request->buildUrl()))
        ->toThrow(InvalidArgumentException::class, 'authority');
    expect(RequestSecurityGuard::pinnedResolution($request->header('Host', '8.8.8.8:443'), $request->buildUrl()))->toBeNull();
});

it('aborts a mismatched connected peer before sending HTTP bytes', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    Assert::assertIsResource($server);
    $handle = curl_init();
    Assert::assertInstanceOf(CurlHandle::class, $handle);

    try {
        $address = stream_socket_get_name($server, false);
        Assert::assertIsString($address);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        $request = HttpRequest::get('http://8.8.8.8:' . $port)->blockPrivateNetworks()->timeout(1);
        $headers = new ResponseHeaderCollector();
        $body = new ResponseBodyCollector($request, $headers);
        $configurator = new CurlHandleConfigurator();
        if (!defined('CURLOPT_PREREQFUNCTION') || !defined('CURL_PREREQFUNC_OK') || !defined('CURL_PREREQFUNC_ABORT')) {
            expect(fn() => $configurator->configure($handle, $request, $headers, $body))->toThrow(InvalidArgumentException::class, 'prerequisite callback');

            return;
        }
        $configurator->configure($handle, $request, $headers, $body);
        expect(curl_setopt($handle, CURLOPT_CONNECT_TO, ['8.8.8.8:' . $port . ':127.0.0.1:' . $port]))->toBeTrue();
        expect(curl_exec($handle))->toBeFalse()
            ->and(curl_errno($handle))->toBe(CURLE_ABORTED_BY_CALLBACK);
        $connection = stream_socket_accept($server, 1);
        Assert::assertIsResource($connection);
        try {
            stream_set_timeout($connection, 1);
            expect(stream_get_contents($connection))->toBe('');
        } finally {
            fclose($connection);
        }
    } finally {
        fclose($server);
        unset($handle);
    }
});

it('rejects malformed DNS authority before strict resolution and connection', function (): void {
    foreach (['example.test,other.test', 'bad_host.test', 'example..test'] as $host) {
        $url = 'https://' . $host;
        expect(fn() => RequestSecurityGuard::pinnedResolution(HttpRequest::get($url)->blockPrivateNetworks(), $url))
            ->toThrow(InvalidArgumentException::class);
    }
});
