<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\ValueObject;

interface AttachmentContentResolver
{
    public function contents(): string;

    /**
     * Writes to a stream resource and rejects invalid targets.
     */
    public function streamTo(mixed $stream): void;
}
