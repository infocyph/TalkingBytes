<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Http\Body;

final readonly class RawBody implements HttpBody
{
    public function __construct(
        private string $content,
        private string $type = 'text/plain',
    ) {}

    #[\Override]
    public function contentType(): string
    {
        return $this->type;
    }

    #[\Override]
    public function toCurlPayload(): string
    {
        return $this->content;
    }
}
