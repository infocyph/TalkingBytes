<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Http\Cookie\Cookie;
use Infocyph\TalkingBytes\Http\Cookie\CookieJar;
use Infocyph\TalkingBytes\Http\HttpClient;
use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\HttpResponse;
use Infocyph\TalkingBytes\Http\Testing\FakeHttpTransport;
use PHPUnit\Framework\Assert;

function talkingBytesTestCookieHeader(HttpRequest $request): string
{
    $header = $request->headers->get('Cookie');
    Assert::assertIsString($header);

    return $header;
}

it('stores set-cookie headers and applies cookies to next matching request', function (): void {
    $transport = (new FakeHttpTransport)
        ->pushJson(['ok' => true], 200, [
            'Set-Cookie' => [
                'session=abc123; Path=/; HttpOnly',
                'theme=dark; Path=/',
            ],
        ])
        ->pushJson(['ok' => true], 200);

    $client = HttpClient::fake($transport)->withCookieJar(new CookieJar);

    $client->get('https://api.example.test/login');
    $client->get('https://api.example.test/orders');

    $sent = $transport->sentRequests();

    expect($sent)->toHaveCount(2);
    expect(talkingBytesTestCookieHeader($sent[1]))->toContain('session=abc123');
    expect(talkingBytesTestCookieHeader($sent[1]))->toContain('theme=dark');
});

it('respects secure and path cookie constraints', function (): void {
    $transport = (new FakeHttpTransport)
        ->pushJson(['ok' => true], 200, [
            'Set-Cookie' => [
                'secure_cookie=1; Path=/secure; Secure',
                'public_cookie=1; Path=/',
            ],
        ])
        ->pushJson(['ok' => true], 200)
        ->pushJson(['ok' => true], 200);

    $client = HttpClient::fake($transport)->withCookieJar(new CookieJar);

    $client->get('https://api.example.test/secure/login');
    $client->get('http://api.example.test/secure/orders');
    $client->get('https://api.example.test/public');

    $sent = $transport->sentRequests();

    expect(talkingBytesTestCookieHeader($sent[1]))->toContain('public_cookie=1');
    expect(talkingBytesTestCookieHeader($sent[1]))->not->toContain('secure_cookie=1');

    expect(talkingBytesTestCookieHeader($sent[2]))->toContain('public_cookie=1');
    expect(talkingBytesTestCookieHeader($sent[2]))->not->toContain('secure_cookie=1');
});

it('does not override explicit request cookies', function (): void {
    $transport = (new FakeHttpTransport)
        ->pushJson(['ok' => true], 200, [
            'Set-Cookie' => 'session=jar-value; Path=/',
        ])
        ->pushJson(['ok' => true], 200);

    $client = HttpClient::fake($transport)->withCookieJar(new CookieJar);

    $client->get('https://api.example.test/login');
    $client->send(
        HttpRequest::get('https://api.example.test/orders')
            ->header('Cookie', 'session=explicit-value'),
    );

    $sent = $transport->sentRequests();

    expect(talkingBytesTestCookieHeader($sent[1]))->toContain('session=explicit-value');
    expect(talkingBytesTestCookieHeader($sent[1]))->not->toContain('session=jar-value');
});

it('rejects cookies scoped outside the response origin', function (): void {
    $transport = (new FakeHttpTransport)
        ->pushJson(['ok' => true], 200, [
            'Set-Cookie' => [
                'session=leaked; Domain=attacker.test; Path=/',
                'wide=leaked; Domain=test; Path=/',
            ],
        ])
        ->pushJson(['ok' => true], 200);

    $client = HttpClient::fake($transport)->withCookieJar(new CookieJar);

    $client->get('https://api.example.test/login');
    $client->get('https://attacker.test/orders');

    expect($transport->sentRequests()[1]->headers->get('Cookie'))->toBeNull();
});

it('accepts parent-domain cookies and applies rfc path boundaries', function (): void {
    $transport = (new FakeHttpTransport)
        ->pushJson(['ok' => true], 200, [
            'Set-Cookie' => 'session=shared; Domain=example.test; Path=/api',
        ])
        ->pushJson(['ok' => true], 200)
        ->pushJson(['ok' => true], 200);

    $client = HttpClient::fake($transport)->withCookieJar(new CookieJar(
        allowDomainCookies: true,
        allowedParentDomains: ['example.test'],
    ));

    $client->get('https://api.example.test/api/login');
    $client->get('https://www.example.test/apix');
    $client->get('https://www.example.test/api/orders');

    $sent = $transport->sentRequests();

    expect($sent[1]->headers->get('Cookie'))->toBeNull();
    expect(talkingBytesTestCookieHeader($sent[2]))->toContain('session=shared');
});

it('bounds cookie storage and ignores malformed response cookies', function (): void {
    $jar = new CookieJar(maxCookies: 1);
    $jar->remember(new Cookie('first', '1', 'example.test'));
    $jar->remember(new Cookie('second', '2', 'example.test'));

    $transport = (new FakeHttpTransport)
        ->pushJson(['ok' => true], 200, ['Set-Cookie' => 'bad name=value; Path=/']);
    HttpClient::fake($transport)
        ->withCookieJar($jar)
        ->get('https://example.test/');

    expect($jar->count())->toBe(1);
    expect($jar->all())->toHaveKey('example.test|/|first');
    expect(fn() => new CookieJar(maxCookies: 0))->toThrow(InvalidArgumentException::class);
});

it('validates cookie names and values at construction', function (): void {
    expect(fn() => new Cookie('bad name', 'value', 'example.test'))
        ->toThrow(InvalidArgumentException::class, 'Cookie name contains invalid characters.');
    expect(fn() => new Cookie('session', "value; injected=1", 'example.test'))
        ->toThrow(InvalidArgumentException::class, 'Cookie value contains invalid characters.');
});


it('fails closed for domain cookies without an explicit sharing policy', function (): void {
    $transport = (new FakeHttpTransport)
        ->pushJson(['ok' => true], 200, [
            'Set-Cookie' => 'session=injected; Domain=co.uk; Path=/',
        ])
        ->pushJson(['ok' => true], 200);

    $client = HttpClient::fake($transport)->withCookieJar(new CookieJar(allowDomainCookies: true));

    $client->get('https://attacker.co.uk/login');
    $client->get('https://victim.co.uk/orders');

    expect($transport->sentRequests()[1]->headers->get('Cookie'))->toBeNull();
});

it('accepts only explicitly allowed domain-cookie scopes', function (): void {
    $jar = new CookieJar(
        allowDomainCookies: true,
        allowedParentDomains: ['example.test'],
    );
    $response = new \Infocyph\TalkingBytes\Http\HttpResponse(
        200,
        '',
        ['Set-Cookie' => 'shared=1; Domain=example.test; Path=/'],
    );

    $jar->storeFromResponse($response, 'https://api.example.test/login');
    $request = $jar->applyToRequest(HttpRequest::get('https://www.example.test/orders'));

    expect(talkingBytesTestCookieHeader($request))->toContain('shared=1');
});


it('prevents insecure origins from overwriting or deleting secure cookies', function (): void {
    $jar = new CookieJar();
    $jar->storeFromResponse(
        new HttpResponse(200, '', ['Set-Cookie' => 'session=secret; Path=/; Secure']),
        'https://api.example.test/login',
    );

    $jar->storeFromResponse(
        new HttpResponse(200, '', ['Set-Cookie' => 'session=attacker; Path=/']),
        'http://api.example.test/login',
    );
    $jar->storeFromResponse(
        new HttpResponse(200, '', ['Set-Cookie' => 'session=gone; Path=/; Max-Age=0']),
        'http://api.example.test/login',
    );

    $request = $jar->applyToRequest(HttpRequest::get('https://api.example.test/orders'));
    expect(talkingBytesTestCookieHeader($request))->toContain('session=secret')
        ->and(talkingBytesTestCookieHeader($request))->not->toContain('attacker');
});

it('rejects Secure cookies delivered by insecure origins', function (): void {
    $jar = new CookieJar();
    $jar->storeFromResponse(
        new HttpResponse(200, '', ['Set-Cookie' => 'session=attacker; Path=/; Secure']),
        'http://api.example.test/login',
    );

    expect($jar->count())->toBe(0);
});

it('enforces __Secure- and __Host- cookie prefixes', function (): void {
    $jar = new CookieJar(
        allowDomainCookies: true,
        allowedParentDomains: ['example.test'],
    );

    $response = new HttpResponse(200, '', ['Set-Cookie' => [
        '__Secure-good=1; Path=/; Secure',
        '__Secure-no-flag=1; Path=/',
        '__Host-good=1; Path=/; Secure',
        '__Host-domain=1; Domain=example.test; Path=/; Secure',
        '__Host-path=1; Path=/api; Secure',
    ]]);
    $jar->storeFromResponse($response, 'https://api.example.test/login');

    $cookies = $jar->all();
    expect($cookies)->toHaveKey('api.example.test|/|__Secure-good')
        ->and($cookies)->toHaveKey('api.example.test|/|__Host-good')
        ->and($cookies)->not->toHaveKey('api.example.test|/|__Secure-no-flag')
        ->and($cookies)->not->toHaveKey('example.test|/|__Host-domain')
        ->and($cookies)->not->toHaveKey('api.example.test|/api|__Host-path');
});
