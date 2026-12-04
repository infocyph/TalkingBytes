<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Grpc\GrpcClient;
use Infocyph\TalkingBytes\Grpc\GrpcMetadata;
use Infocyph\TalkingBytes\Grpc\Sender\GrpcRequest;
use Infocyph\TalkingBytes\Grpc\Sender\GrpcResponse;
use Infocyph\TalkingBytes\Grpc\Native\GeneratedStubGrpcInvoker;
use PHPUnit\Framework\Assert;

it('adapts generated grpc stub unary and stream calls', function (): void {
    $stub = new class {
        /** @var list<array{method: string, message?: mixed, metadata: array<string, list<string>>, options: array<string, mixed>}> */
        public array $captures = [];

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function Chat(array $metadata = [], array $options = []): object
        {
            $this->captures[] = ['method' => 'Chat', 'metadata' => $metadata, 'options' => $options];

            return new class {
                /** @var list<mixed> */
                private array $written = [];

                public function closeWrite(): void
                {
                    Assert::assertCount(2, $this->written);
                }

                /** @return array<string, list<string>> */
                public function getMetadata(): array
                {
                    return ['x-header' => ['chat']];
                }

                /** @return array<string, list<string>> */
                public function getTrailingMetadata(): array
                {
                    return ['x-trailer' => ['chat-end']];
                }

                /** @return array{reply: int}|null */
                public function read(): ?array
                {
                    /** @var list<array{reply: int}> $messages */
                    static $messages = [['reply' => 1], ['reply' => 2]];
                    if ($messages === []) {
                        return null;
                    }

                    return array_shift($messages);
                }

                public function getStatus(): object
                {
                    return (object) ['code' => 0];
                }

                public function write(mixed $message): void
                {
                    $this->written[] = $message;
                }
            };
        }

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function Create(mixed $message, array $metadata = [], array $options = []): object
        {
            $this->captures[] = [
                'method' => 'Create',
                'message' => $message,
                'metadata' => $metadata,
                'options' => $options,
            ];

            return new class {
                /** @return array<string, list<string>> */
                public function getMetadata(): array
                {
                    return ['x-header' => ['create']];
                }

                /** @return array<string, list<string>> */
                public function getTrailingMetadata(): array
                {
                    return ['x-trailer' => ['create-end']];
                }

                /** @return array{array{id: int}, array{code: int}} */
                public function wait(): array
                {
                    return [['id' => 1001], ['code' => 0]];
                }
            };
        }

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function List(mixed $message, array $metadata = [], array $options = []): object
        {
            $this->captures[] = [
                'method' => 'List',
                'message' => $message,
                'metadata' => $metadata,
                'options' => $options,
            ];

            return new class {
                /** @return array<string, list<string>> */
                public function getMetadata(): array
                {
                    return ['x-header' => ['list']];
                }

                /** @return array<string, list<string>> */
                public function getTrailingMetadata(): array
                {
                    return ['x-trailer' => ['list-end']];
                }

                /** @return list<array{row: int}> */
                public function responses(): array
                {
                    return [['row' => 1], ['row' => 2]];
                }

                public function getStatus(): object
                {
                    return (object) ['code' => 0];
                }
            };
        }

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function Upload(array $metadata = [], array $options = []): object
        {
            $this->captures[] = ['method' => 'Upload', 'metadata' => $metadata, 'options' => $options];

            return new class {
                /** @return array<string, list<string>> */
                public function getMetadata(): array
                {
                    return ['x-header' => ['upload']];
                }

                /** @return array<string, list<string>> */
                public function getTrailingMetadata(): array
                {
                    return ['x-trailer' => ['upload-end']];
                }

                /** @return array{array{uploaded: bool}, array{code: int}} */
                public function wait(): array
                {
                    return [['uploaded' => true], ['code' => 0]];
                }

                public function writesDone(): void {}

                public function write(mixed $message): void {}
            };
        }
    };

    $adapter = new GeneratedStubGrpcInvoker($stub);
    $client = GrpcClient::usingNativeStreaming($adapter, $adapter);

    $unary = $client->send(new GrpcRequest(
        method: 'Orders/Create',
        message: ['name' => 'A'],
        headers: (new GrpcMetadata())->withValue('x-request-id', 'req-1'),
        deadlineSeconds: 1.5,
    ));

    $serverChunks = [];
    $server = $client->serverStream(
        new GrpcRequest('Orders/List', ['page' => 1], deadlineSeconds: 2.0),
        static function (mixed $message) use (&$serverChunks): void {
            $serverChunks[] = $message;
        },
    );

    $clientOnly = $client->clientStream(
        method: 'Orders/Upload',
        messages: [['id' => 1], ['id' => 2]],
        headers: (new GrpcMetadata())->withValue('x-upload', 'yes'),
    );

    $bidiChunks = [];
    $bidi = $client->bidiStream(
        method: 'Orders/Chat',
        messages: [['a' => 1], ['a' => 2]],
        onMessage: static function (mixed $message) use (&$bidiChunks): void {
            $bidiChunks[] = $message;
        },
    );

    Assert::assertInstanceOf(GrpcResponse::class, $unary->response);
    Assert::assertIsArray($unary->response->message);
    expect($unary->successful)->toBeTrue()
        ->and($unary->response->message['id'])->toBe(1001)
        ->and($unary->response->trailers->first('x-trailer'))->toBe('create-end')
        ->and($server->successful)->toBeTrue()
        ->and($serverChunks)->toHaveCount(2)
        ->and($clientOnly->successful)->toBeTrue()
        ->and($bidi->successful)->toBeTrue()
        ->and($bidiChunks)->toHaveCount(2)
        ->and($stub->captures[0]['options']['timeout'])->toBe(1_500_000);
});

it('uses method map when grpc method path differs from stub method name', function (): void {
    $stub = new class {
        /** @var list<array{message?: mixed, method?: string, metadata: array<string, list<string>>, options: array<string, mixed>}> */
        public array $captures = [];

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function CreateOrder(mixed $message, array $metadata = [], array $options = []): object
        {
            $this->captures[] = [
                'method' => 'CreateOrder',
                'message' => $message,
                'metadata' => $metadata,
                'options' => $options,
            ];

            return new class {
                /** @return array{array{ok: bool}, array{code: int}} */
                public function wait(): array
                {
                    return [['ok' => true], ['code' => 0]];
                }
            };
        }
    };

    $adapter = new GeneratedStubGrpcInvoker($stub, [
        '/orders.v1.OrderService/Create' => 'CreateOrder',
    ]);

    $client = GrpcClient::usingNative($adapter);
    $result = $client->send(new GrpcRequest('/orders.v1.OrderService/Create', ['id' => 7]));

    Assert::assertInstanceOf(GrpcResponse::class, $result->response);
    Assert::assertIsArray($result->response->message);
    expect($result->successful)->toBeTrue()
        ->and($result->response->message['ok'])->toBeTrue();
});


it('does not reinvoke a stream method when the stub throws an internal type error', function (): void {
    $stub = new class {
        public int $calls = 0;

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         *
         * @throws \TypeError
         */
        public function Upload(array $metadata = [], array $options = []): never
        {
            unset($metadata, $options);
            $this->calls++;

            throw new TypeError('internal generated stub type error');
        }
    };

    $client = GrpcClient::usingGeneratedStub($stub);
    $result = $client->clientStream(
        method: 'Orders/Upload',
        messages: [['id' => 1]],
    );

    expect($result->successful)->toBeFalse();
    expect($stub->calls)->toBe(1);
    expect($result->error)->toContain('internal generated stub type error');
});

it('resolves three argument stream open shape before invocation', function (): void {
    $stub = new class {
        /** @var list<array{message?: mixed, method?: string, metadata: array<string, list<string>>, options: array<string, mixed>}> */
        public array $captures = [];

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function Upload(mixed $message = null, array $metadata = [], array $options = []): object
        {
            $this->captures[] = [
                'message' => $message,
                'metadata' => $metadata,
                'options' => $options,
            ];

            return new class {
                /** @return array{array{ok: bool}, array{code: int}} */
                public function wait(): array
                {
                    return [['ok' => true], ['code' => 0]];
                }

                public function writesDone(): void {}

                public function write(mixed $message): void
                {
                    unset($message);
                }
            };
        }
    };

    $result = GrpcClient::usingGeneratedStub($stub)->clientStream(
        method: 'Orders/Upload',
        messages: [['id' => 1]],
        headers: (new GrpcMetadata())->withValue('x-upload', 'yes'),
        deadlineSeconds: 1.0,
    );

    expect($result->successful)->toBeTrue();
    expect($stub->captures)->toHaveCount(1);
    $capture = $stub->captures[0];
    Assert::assertArrayHasKey('message', $capture);
    expect($capture['message'] ?? null)->toBeNull();
    expect($stub->captures[0]['metadata']['x-upload'][0] ?? null)->toBe('yes');
    expect($stub->captures[0]['options']['timeout'] ?? null)->toBe(1_000_000);
});

it('validates explicit generated method maps at adapter construction', function (): void {
    $stub = new class {
        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function Create(mixed $message, array $metadata = [], array $options = []): object
        {
            unset($message, $metadata, $options);

            return new class {
                /** @return array{array{ok: bool}, array{code: int}} */
                public function wait(): array
                {
                    return [['ok' => true], ['code' => 0]];
                }
            };
        }
    };

    expect(fn() => new GeneratedStubGrpcInvoker($stub, [
        '/orders.v1.OrderService/Create' => 'Missing',
    ]))->toThrow(InvalidArgumentException::class, 'was not found');

    expect(fn() => new GeneratedStubGrpcInvoker($stub, [
        ' orders.v1.OrderService/Create' => 'Create',
    ]))->toThrow(InvalidArgumentException::class, 'surrounding whitespace');
});

final class TalkingBytesGeneratedCancellationState
{
    public bool $requested = false;
}

it('cancels generated client streams between outbound writes', function (): void {
    $state = new TalkingBytesGeneratedCancellationState();

    $stub = new class($state) {
        public ?object $call = null;

               public function __construct(private TalkingBytesGeneratedCancellationState $state) {}

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function Upload(array $metadata = [], array $options = []): object
        {
            unset($metadata, $options);
            $state = $this->state;

            return $this->call = new class($state) {
                public bool $cancelled = false;

                public int $writes = 0;

                               public function __construct(private TalkingBytesGeneratedCancellationState $state) {}

                public function cancel(): void
                {
                    $this->cancelled = true;
                }

                /** @return array{array{ok: bool}, array{code: int}} */
                public function wait(): array
                {
                    return [['ok' => true], ['code' => 0]];
                }

                public function writesDone(): void {}

                public function write(mixed $message): void
                {
                    unset($message);
                    $this->writes++;
                    $this->state->requested = true;
                }
            };
        }
    };

    $signal = CancellationSignal::fromCallable(static fn(): bool => $state->requested);
    $result = GrpcClient::usingGeneratedStub($stub, cancellation: $signal)->clientStream(
        method: 'Orders/Upload',
        messages: [['id' => 1], ['id' => 2]],
    );

    expect($result->successful)->toBeFalse();
    Assert::assertIsObject($stub->call);
    $callState = get_object_vars($stub->call);
    expect($callState['writes'] ?? null)->toBe(1);
    expect($callState['cancelled'] ?? null)->toBeTrue();
    expect($result->error)->toContain('cancelled');
});

it('cancels the native stream when a response callback fails', function (): void {
    $stub = new class {
        public ?object $call = null;

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function List(mixed $message, array $metadata = [], array $options = []): object
        {
            unset($message, $metadata, $options);

            return $this->call = new class {
                public bool $cancelled = false;

                public function cancel(): void
                {
                    $this->cancelled = true;
                }

                /** @return iterable<int, array{row: int}> */
                public function responses(): iterable
                {
                    yield ['row' => 1];
                    yield ['row' => 2];
                }

                /** @return array{null, array{code: int}} */
                public function wait(): array
                {
                    return [null, ['code' => 0]];
                }
            };
        }
    };

    $result = GrpcClient::usingGeneratedStub($stub)->serverStream(
        new GrpcRequest('Orders/List', ['page' => 1]),
        static function (mixed $message): void {
            unset($message);

            throw new RuntimeException('consumer callback failed');
        },
    );

    expect($result->successful)->toBeFalse();
    Assert::assertIsObject($stub->call);
    expect(get_object_vars($stub->call)['cancelled'] ?? null)->toBeTrue();
    expect($result->error)->toContain('consumer callback failed');
});


it('finalizes upstream-shaped server and bidi streams with getStatus', function (): void {
    $stub = new class {
        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function List(mixed $message, array $metadata = [], array $options = []): object
        {
            unset($message, $metadata, $options);

            return new class {
                /** @return array<string, list<string>> */
                public function getMetadata(): array
                {
                    return ['x-header' => ['list']];
                }

                public function getStatus(): object
                {
                    return (object) ['code' => 0, 'details' => 'ok'];
                }

                /** @return array<string, list<string>> */
                public function getTrailingMetadata(): array
                {
                    return ['x-trailer' => ['list-end']];
                }

                /** @return iterable<int, array{row: int}> */
                public function responses(): iterable
                {
                    yield ['row' => 1];
                    yield ['row' => 2];
                }
            };
        }

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function Chat(array $metadata = [], array $options = []): object
        {
            unset($metadata, $options);

            return new class {
                private int $read = 0;

                public function closeWrite(): void {}

                public function getStatus(): object
                {
                    return (object) ['code' => 0, 'details' => 'complete'];
                }

                /** @return array{reply: int}|null */
                public function read(): ?array
                {
                    $this->read++;

                    return $this->read <= 2 ? ['reply' => $this->read] : null;
                }

                public function write(mixed $message): void
                {
                    unset($message);
                }
            };
        }
    };

    $client = GrpcClient::usingGeneratedStub($stub);

    $serverChunks = [];
    $server = $client->serverStream(
        new GrpcRequest('Orders/List', ['page' => 1]),
        static function (mixed $message) use (&$serverChunks): void {
            $serverChunks[] = $message;
        },
    );

    $bidiChunks = [];
    $bidi = $client->bidiStream(
        method: 'Orders/Chat',
        messages: [['id' => 1], ['id' => 2]],
        onMessage: static function (mixed $message) use (&$bidiChunks): void {
            $bidiChunks[] = $message;
        },
    );

    expect($server->successful)->toBeTrue();
    expect($serverChunks)->toHaveCount(2);
    Assert::assertInstanceOf(GrpcResponse::class, $server->response);
    expect($server->response->trailers->first('x-trailer'))->toBe('list-end');
    expect($bidi->successful)->toBeTrue();
    expect($bidiChunks)->toHaveCount(2);
});

it('preserves non-ok getStatus results for generated streams', function (): void {
    $stub = new class {
        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function List(mixed $message, array $metadata = [], array $options = []): object
        {
            unset($message, $metadata, $options);

            return new class {
                public function getStatus(): object
                {
                    return (object) ['code' => 13, 'details' => 'upstream failure'];
                }

                /** @return iterable<int, array{row: int}> */
                public function responses(): iterable
                {
                    yield ['row' => 1];
                }
            };
        }
    };

    $result = GrpcClient::usingGeneratedStub($stub)->serverStream(
        new GrpcRequest('Orders/List', []),
        static function (mixed $message): void {
            unset($message);
        },
    );

    expect($result->successful)->toBeFalse();
    expect($result->statusCode)->toBe(13);
});


it('documents that generated bidi flow is write-then-read rather than interactive full duplex', function (): void {
    $cancelled = false;
    $stub = new class($cancelled) {
        public function __construct(private bool &$cancelled) {}

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function Chat(array $metadata = [], array $options = []): object
        {
            unset($metadata, $options);

            return new class($this->cancelled) {
                private int $writes = 0;

                private bool $readStarted = false;

                public function __construct(private bool &$cancelled) {}

                public function cancel(): void
                {
                    if (!$this->cancelled) {
                        $this->cancelled = true;
                    }
                }

                public function closeWrite(): void {}

                public function getStatus(): object
                {
                    return (object) ['code' => 0];
                }

                public function read(): null
                {
                    $this->readStarted = true;

                    return null;
                }

                /** @throws \RuntimeException */
                public function write(mixed $message): void
                {
                    unset($message);
                    $this->writes++;

                    if ($this->writes > 1 && !$this->readStarted) {
                        throw new RuntimeException('interactive peer requires an inbound read before the next write');
                    }
                }
            };
        }
    };

    $result = GrpcClient::usingGeneratedStub($stub)->bidiStream(
        method: 'Orders/Chat',
        messages: [['id' => 1], ['id' => 2]],
        onMessage: static function (mixed $message): void {
            unset($message);
        },
    );

    expect($result->successful)->toBeFalse();
    expect($result->error)->toContain('interactive peer requires an inbound read');
    expect($cancelled)->toBeTrue();
});


it('does not invoke a generated unary stub when cancellation is already requested', function (): void {
    $stub = new class {
        public int $calls = 0;

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         */
        public function Create(mixed $message, array $metadata = [], array $options = []): object
        {
            unset($message, $metadata, $options);
            $this->calls++;

            return new class {
                /** @return array{array{ok: bool}, array{code: int}} */
                public function wait(): array
                {
                    return [['ok' => true], ['code' => 0]];
                }
            };
        }
    };

    $result = GrpcClient::usingGeneratedStub(
        $stub,
        cancellation: CancellationSignal::fromCallable(static fn(): bool => true),
    )->send(new GrpcRequest('Orders/Create', ['id' => 1]));

    expect($result->successful)->toBeFalse()
        ->and($result->metadata['cancelled'] ?? false)->toBeTrue()
        ->and($stub->calls)->toBe(0);
});


it('does not open generated grpc streams when cancellation is already requested', function (): void {
    $stub = new class {
        public int $calls = 0;

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         *
         * @throws \RuntimeException
         */
        public function Chat(array $metadata = [], array $options = []): never
        {
            unset($metadata, $options);
            $this->calls++;

            throw new RuntimeException('bidi stream should not open');
        }

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         *
         * @throws \RuntimeException
         */
        public function List(mixed $message, array $metadata = [], array $options = []): never
        {
            unset($message, $metadata, $options);
            $this->calls++;

            throw new RuntimeException('server stream should not open');
        }

        /**
         * @param array<string, list<string>> $metadata
         * @param array<string, mixed> $options
         *
         * @throws \RuntimeException
         */
        public function Upload(array $metadata = [], array $options = []): never
        {
            unset($metadata, $options);
            $this->calls++;

            throw new RuntimeException('client stream should not open');
        }
    };

    $client = GrpcClient::usingGeneratedStub(
        $stub,
        cancellation: CancellationSignal::fromCallable(static fn(): bool => true),
    );

    $server = $client->serverStream(
        new GrpcRequest('Orders/List', []),
        static function (mixed $message): void {
            unset($message);
        },
    );
    $clientStream = $client->clientStream('Orders/Upload', [['id' => 1]]);
    $bidi = $client->bidiStream(
        'Orders/Chat',
        [['id' => 1]],
        static function (mixed $message): void {
            unset($message);
        },
    );

    expect($server->metadata['cancelled'] ?? false)->toBeTrue()
        ->and($clientStream->metadata['cancelled'] ?? false)->toBeTrue()
        ->and($bidi->metadata['cancelled'] ?? false)->toBeTrue()
        ->and($stub->calls)->toBe(0);
});
