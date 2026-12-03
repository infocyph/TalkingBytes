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
            $payload = json_encode($value, JSON_THROW_ON_ERROR | $flags);
        } catch (JsonException $exception) {
            throw new \InvalidArgumentException('Failed to encode JSON request body.', previous: $exception);
        }
        if (!is_string($payload)) {
            throw new \InvalidArgumentException('Failed to encode JSON request body.');
        }
        $this->payload = $payload;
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
}
