<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Http\Body;

use JsonException;

final readonly class JsonBody implements HttpBody
{
    private string $payload;

    /** @throws \InvalidArgumentException */
    public function __construct(mixed $value, int $flags = 0)
    {
        try {
            $this->payload = self::requireEncoded(json_encode($value, JSON_THROW_ON_ERROR | $flags));
        } catch (JsonException $exception) {
            throw new \InvalidArgumentException('Failed to encode JSON request body.', previous: $exception);
        }
    }

    #[\Override]
    public function contentType(): string
    {
        return 'application/json';
    }

    #[\Override]
    public function toCurlPayload(): string
    {
        return $this->payload;
    }

    /** @throws \InvalidArgumentException */
    private static function requireEncoded(string|false $payload): string
    {
        if ($payload === false) {
            throw new \InvalidArgumentException('Failed to encode JSON request body.');
        }

        return $payload;
    }
}
