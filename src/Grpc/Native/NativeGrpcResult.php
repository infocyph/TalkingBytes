<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Grpc\Native;

use Infocyph\TalkingBytes\Grpc\GrpcMetadata;

final readonly class NativeGrpcResult
{
    public GrpcMetadata $headers;

    public GrpcMetadata $trailers;

    /**
     * @param array<string, mixed> $metadata
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public int $statusCode,
        public mixed $message = null,
        ?GrpcMetadata $headers = null,
        ?GrpcMetadata $trailers = null,
        public array $metadata = [],
    ) {
        $this->headers = $headers ?? new GrpcMetadata();
        $this->trailers = $trailers ?? new GrpcMetadata();
    }
}
