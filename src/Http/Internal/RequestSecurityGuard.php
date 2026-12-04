<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Http\Internal;

use Infocyph\TalkingBytes\Http\HttpRequest;
use InvalidArgumentException;

final class RequestSecurityGuard
{
    /** @throws InvalidArgumentException */
    public static function assertAllowed(HttpRequest $request, ?string $url = null): void
    {
        $host = self::validatedHost($request, $url ?? $request->buildUrl());
        if (($request->metadata['security_block_private_networks'] ?? false) === true) {
            self::strictAddresses($host);
        }
    }

    /** @throws InvalidArgumentException */
    public static function assertHostAllowed(HttpRequest $request, string $url): void
    {
        self::validatedHost($request, $url);
    }

    public static function matchesPeer(string $url, ?string $pin, string $peer, int $port): bool
    {
        if ($port !== self::portForUrl($url) || self::isPrivateOrReservedIp($peer)) {
            return false;
        }

        $peerBytes = inet_pton(self::mappedIpv4($peer) ?? $peer);
        if ($peerBytes === false) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host)) {
            return false;
        }
        $addresses = $pin === null ? [self::normalizeHost($host)] : explode(',', explode(':', $pin, 3)[2] ?? '');
        foreach ($addresses as $address) {
            $address = self::normalizeHost($address);
            if (inet_pton(self::mappedIpv4($address) ?? $address) === $peerBytes) {
                return true;
            }
        }

        return false;
    }

    /** @throws InvalidArgumentException */
    public static function pinnedResolution(HttpRequest $request, string $url): ?string
    {
        $host = self::validatedHost($request, $url);
        if (($request->metadata['security_block_private_networks'] ?? false) !== true) {
            return null;
        }

        // Validate and pin the same DNS answer set, without a second resolution.
        $addresses = self::strictAddresses($host);
        if ($addresses === null) {
            return null;
        }
        $authority = parse_url($url, PHP_URL_HOST);
        if (!is_string($authority) || filter_var($authority, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new InvalidArgumentException('HTTP request has an invalid DNS authority.');
        }

        return sprintf(
            '%s:%d:%s',
            $authority,
            self::portForUrl($url),
            implode(',', array_map(self::formatResolveAddress(...), $addresses)),
        );
    }

    /** @throws InvalidArgumentException */
    private static function assertStrictAuthority(HttpRequest $request, string $url): void
    {
        if ($request->options->proxy !== null) {
            throw new InvalidArgumentException('Strict private-network protection cannot be combined with a remote proxy.');
        }

        $header = $request->headers->get('Host');
        if ($header === null) {
            return;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $port = self::portForUrl($url);
        $defaultPort = strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80;
        $allowed = [$host . ':' . $port];
        if ($port === $defaultPort) {
            $allowed[] = $host;
        }
        if (!is_string($header) || !in_array(strtolower($header), $allowed, true)) {
            throw new InvalidArgumentException('Strict HTTP Host header must match the request URI authority.');
        }
    }

    /** @throws InvalidArgumentException */
    private static function formatResolveAddress(string $address): string
    {
        $packed = inet_pton($address);
        if ($packed === false) {
            throw new InvalidArgumentException('Invalid IP address in strict HTTP resolution.');
        }
        $canonical = inet_ntop($packed);
        if ($canonical === false || self::isPrivateOrReservedIp($canonical)) {
            throw new InvalidArgumentException('Invalid or non-public IP address in strict HTTP resolution.');
        }

        return strlen($packed) === 16 ? '[' . $canonical . ']' : $canonical;
    }

    /** @throws \LogicException */
    private static function inCidr(string $addressBytes, string $cidr): bool
    {
        $pair = explode('/', $cidr, 2);
        if (count($pair) !== 2 || preg_match('/^[0-9]+$/D', $pair[1]) !== 1) {
            throw new \LogicException('Invalid internal CIDR range.');
        }

        [$network, $prefixText] = $pair;
        $networkBytes = inet_pton($network);
        if ($networkBytes === false || strlen($addressBytes) !== strlen($networkBytes)) {
            return false;
        }

        $prefix = (int) $prefixText;
        if ($prefix > strlen($networkBytes) * 8) {
            throw new \LogicException('Invalid internal CIDR prefix length.');
        }

        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;
        if (substr($addressBytes, 0, $fullBytes) !== substr($networkBytes, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($addressBytes[$fullBytes]) & $mask) === (ord($networkBytes[$fullBytes]) & $mask);
    }

    private static function isPrivateOrReservedIp(string $ip): bool
    {
        $mappedIpv4 = self::mappedIpv4($ip);
        if ($mappedIpv4 !== null) {
            return self::isPrivateOrReservedIp($mappedIpv4);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        $addressBytes = inet_pton($ip);
        if ($addressBytes === false) {
            return true;
        }

        if (strlen($addressBytes) === 4) {
            return array_any([
                '0.0.0.0/8',
                '10.0.0.0/8',
                '100.64.0.0/10',
                '127.0.0.0/8',
                '169.254.0.0/16',
                '172.16.0.0/12',
                '192.0.0.0/24',
                '192.0.2.0/24',
                '192.88.99.0/24',
                '192.168.0.0/16',
                '198.18.0.0/15',
                '198.51.100.0/24',
                '203.0.113.0/24',
                '224.0.0.0/4',
                '240.0.0.0/4',
            ], static fn(string $range): bool => self::inCidr($addressBytes, $range));
        }

        if (strlen($addressBytes) === 16) {
            return array_any([
                '::/96',
                '64:ff9b::/96',
                '64:ff9b:1::/48',
                '100::/64',
                '2001::/32',
                '2001:2::/48',
                '2001:db8::/32',
                '2002::/16',
                '3fff::/20',
                'fc00::/7',
                'fe80::/10',
                'ff00::/8',
            ], static fn(string $range): bool => self::inCidr($addressBytes, $range));
        }

        return true;
    }

    private static function mappedIpv4(string $ip): ?string
    {
        $packed = inet_pton($ip);
        if (
            $packed === false
            || strlen($packed) !== 16
            || substr($packed, 0, 10) !== str_repeat("\0", 10)
            || substr($packed, 10, 2) !== "\xff\xff"
        ) {
            return null;
        }

        $mapped = inet_ntop(substr($packed, 12));

        return is_string($mapped) ? $mapped : null;
    }

    private static function normalizeHost(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return substr($host, 1, -1);
        }

        return rtrim($host, '.');
    }

    /**
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    private static function normalizeHosts(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('HTTP security host policy must contain host names.');
        }

        $hosts = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidArgumentException('HTTP security host policy entries must be non-empty strings.');
            }

            $host = strtolower(self::normalizeHost(trim($item)));
            if ($host === '' || preg_match('/[\\x00-\\x20\\x7F\\/\\?#@]/', $host) === 1) {
                throw new InvalidArgumentException('HTTP security host policy contains an invalid host name.');
            }
            $hosts[] = $host;
        }

        return $hosts;
    }

    private static function portForUrl(string $url): int
    {
        $port = parse_url($url, PHP_URL_PORT);

        return is_int($port) ? $port : (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80);
    }

    /**
     * @return list<string>
     */
    private static function resolveHostAddresses(string $host): array
    {
        $addresses = [];

        set_error_handler(static fn(): bool => true);

        try {
            $records = dns_get_record($host, DNS_A + DNS_AAAA);
        } finally {
            restore_error_handler();
        }

        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $addresses[] = $ip;
                }
            }
        }

        if ($addresses !== []) {
            return $addresses;
        }

        $fallback = gethostbynamel($host);
        if ($fallback === false) {
            return [];
        }

        return array_values(array_filter(
            $fallback,
            static fn(string $value): bool => filter_var($value, FILTER_VALIDATE_IP) !== false,
        ));
    }

    /**
     * @return list<string>|null Null means an already validated IP literal.
     *
     * @throws InvalidArgumentException
     */
    private static function strictAddresses(string $host): ?array
    {
        if (strtolower($host) === 'localhost') {
            throw new InvalidArgumentException(sprintf('HTTP request host resolves to a private or reserved address: %s', $host));
        }

        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$literal && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new InvalidArgumentException('HTTP request has an invalid DNS authority.');
        }
        $addresses = $literal ? [$host] : self::resolveHostAddresses($host);
        if ($addresses === []) {
            throw new InvalidArgumentException(sprintf('HTTP request host could not be resolved safely: %s', $host));
        }

        if (array_any($addresses, self::isPrivateOrReservedIp(...))) {
            throw new InvalidArgumentException(sprintf('HTTP request host resolves to a private or reserved address: %s', $host));
        }

        return $literal ? null : $addresses;
    }

    /** @throws InvalidArgumentException */
    private static function validatedHost(HttpRequest $request, string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new InvalidArgumentException('HTTP request URL must contain a valid host.');
        }
        $host = self::normalizeHost($host);
        $normalizedHost = strtolower($host);

        $policy = self::validatedSecurityPolicy($request->metadata);
        $allowHosts = self::normalizeHosts($policy['security_allow_hosts'] ?? []);
        if ($allowHosts !== [] && !in_array($normalizedHost, $allowHosts, true)) {
            throw new InvalidArgumentException(sprintf('HTTP request host is not allowed: %s', $host));
        }

        $blockHosts = self::normalizeHosts($policy['security_block_hosts'] ?? []);
        if (in_array($normalizedHost, $blockHosts, true)) {
            throw new InvalidArgumentException(sprintf('HTTP request host is blocked: %s', $host));
        }

        if (($policy['security_block_private_networks'] ?? false) === true) {
            self::assertStrictAuthority($request, $url);
        }

        return $host;
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private static function validatedSecurityPolicy(array $policy): array
    {
        foreach (['security_allow_hosts', 'security_block_hosts'] as $key) {
            if (array_key_exists($key, $policy) && !is_array($policy[$key])) {
                throw new InvalidArgumentException(sprintf('HTTP %s must be an array of host names.', $key));
            }
        }
        if (array_key_exists('security_block_private_networks', $policy)
            && !is_bool($policy['security_block_private_networks'])) {
            throw new InvalidArgumentException('HTTP security_block_private_networks must be a boolean.');
        }

        return $policy;
    }
}
