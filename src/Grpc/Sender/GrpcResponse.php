<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Grpc\Sender;

use Infocyph\TalkingBytes\Grpc\GrpcMetadata;
use Infocyph\TalkingBytes\Grpc\GrpcStatus;

final readonly class GrpcResponse
{
    public GrpcMetadata $headers;

    public GrpcMetadata $trailers;

    /**
     * @param array<string, mixed> $metadata
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public GrpcStatus $status,
        public mixed $message,
        ?GrpcMetadata $headers = null,
        ?GrpcMetadata $trailers = null,
        public array $metadata = [],
    ) {
        $this->headers = $headers ?? new GrpcMetadata();
        $this->trailers = $trailers ?? new GrpcMetadata();
    }

    public function isOk(): bool
    {
        return $this->status === GrpcStatus::Ok;
    }
}
