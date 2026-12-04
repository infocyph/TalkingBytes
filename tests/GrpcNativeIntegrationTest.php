<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Grpc\GrpcClient;
use Infocyph\TalkingBytes\Grpc\Sender\GrpcRequest;
use Infocyph\TalkingBytes\Grpc\Sender\GrpcResponse;
use ReflectionMethod;
use RuntimeException;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/Fixtures/filesystem.php';

if (getenv('RUN_GRPC_NATIVE_INTEGRATION') !== '1') {
    return;
}

/**
 * @return class-string
 *
 * @throws \RuntimeException
 */
function talkingBytesNativeDependency(string $class): string
{
    if (!class_exists($class)) {
        throw new RuntimeException('Native gRPC dependency is unavailable: ' . $class);
    }

    return $class;
}

final class TalkingBytesNativeIntegrationStub
{
    private object $stub;

    /** @throws \RuntimeException */
    public function __construct(string $target, bool $tls = false, ?string $rootCertificate = null)
    {
        $credentials = 'Grpc\\ChannelCredentials';

        if (!class_exists($credentials)) {
            throw new RuntimeException('Native gRPC dependencies are unavailable.');
        }

        $credential = $tls
            ? (new ReflectionMethod($credentials, 'createSsl'))->invoke(null, $rootCertificate)
            : (new ReflectionMethod($credentials, 'createInsecure'))->invoke(null);
        if ($tls) {
            Assert::assertIsObject($credential);
        } else {
            Assert::assertNull($credential);
        }
        $this->stub = (new ReflectionClass(talkingBytesNativeDependency('Grpc\\BaseStub')))->newInstance(
            $target,
            ['credentials' => $credential],
        );
    }

    /**
     * @param array<string, list<string>> $metadata
     * @param array<string, mixed> $options
     *
     * @throws \RuntimeException
     */
    public function Bidi(array $metadata = [], array $options = []): object
    {
        return $this->invokeBase('_bidiRequest', [
            '/talkingbytes.Integration/Bidi',
            ['Google\\Protobuf\\GPBEmpty', 'decode'],
            $metadata,
            $options,
        ]);
    }

    /**
     * @param array<string, list<string>> $metadata
     * @param array<string, mixed> $options
     *
     * @throws \RuntimeException
     */
    public function Client(array $metadata = [], array $options = []): object
    {
        return $this->invokeBase('_clientStreamRequest', [
            '/talkingbytes.Integration/Client',
            ['Google\\Protobuf\\GPBEmpty', 'decode'],
            $metadata,
            $options,
        ]);
    }

    /**
     * @param array<string, list<string>> $metadata
     * @param array<string, mixed> $options
     *
     * @throws \RuntimeException
     */
    public function Server(mixed $argument, array $metadata = [], array $options = []): object
    {
        return $this->invokeBase('_serverStreamRequest', [
            '/talkingbytes.Integration/Server',
            $argument,
            ['Google\\Protobuf\\GPBEmpty', 'decode'],
            $metadata,
            $options,
        ]);
    }

    /**
     * @param array<string, list<string>> $metadata
     * @param array<string, mixed> $options
     *
     * @throws \RuntimeException
     */
    public function SlowServer(mixed $argument, array $metadata = [], array $options = []): object
    {
        return $this->invokeBase('_serverStreamRequest', [
            '/talkingbytes.Integration/SlowServer',
            $argument,
            ['Google\\Protobuf\\GPBEmpty', 'decode'],
            $metadata,
            $options,
        ]);
    }

    /**
     * @param array<string, list<string>> $metadata
     * @param array<string, mixed> $options
     *
     * @throws \RuntimeException
     */
    public function Unary(mixed $argument, array $metadata = [], array $options = []): object
    {
        return $this->invokeBase('_simpleRequest', [
            '/talkingbytes.Integration/Unary',
            $argument,
            ['Google\\Protobuf\\GPBEmpty', 'decode'],
            $metadata,
            $options,
        ]);
    }

    /**
     * @param array<string, list<string>> $metadata
     * @param array<string, mixed> $options
     *
     * @throws RuntimeException
     */
    public function Unimplemented(mixed $argument, array $metadata = [], array $options = []): object
    {
        return $this->invokeBase('_simpleRequest', [
            '/talkingbytes.Integration/Unimplemented',
            $argument,
            ['Google\\Protobuf\\GPBEmpty', 'decode'],
            $metadata,
            $options,
        ]);
    }

    /**
     * @param list<mixed> $arguments
     *
     * @throws \RuntimeException
     */
    private function invokeBase(string $method, array $arguments): object
    {
        $result = (new ReflectionMethod($this->stub, $method))->invokeArgs($this->stub, $arguments);
        if (!is_object($result)) {
            throw new RuntimeException(sprintf('Native gRPC stub method "%s" did not return a call object.', $method));
        }

        return $result;
    }
}

final class TalkingBytesNativeGrpcServer
{
    /** @param array<int, resource|null> $pipes */
    private function __construct(
        private mixed $process,
        private array $pipes,
        private string $directory,
        public readonly int $port,
        private readonly bool $tls,
    ) {}

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \ReflectionException
     *
     * @throws \RuntimeException
     */
    public function client(
        ?CancellationSignal $cancellation = null,
        ?string $rootCertificate = null,
        string $host = '127.0.0.1',
    ): GrpcClient {
        return GrpcClient::usingGeneratedStub(
            $this->stub($rootCertificate, $host),
            cancellation: $cancellation,
        );
    }

    /** @throws RuntimeException */
    public function stub(?string $rootCertificate = null, string $host = '127.0.0.1'): TalkingBytesNativeIntegrationStub
    {
        return new TalkingBytesNativeIntegrationStub($host . ':' . $this->port, $this->tls, $rootCertificate);
    }

    /**
     * @throws \RuntimeException
     *
     * @throws \Throwable
     */
    public static function start(bool $tls = false): self
    {
        $directory = sys_get_temp_dir() . '/tb-grpc-native-' . bin2hex(random_bytes(6));
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create native gRPC integration directory.');
        }

        $ready = $directory . '/ready.json';
        $python = getenv('GRPC_PYTHON_BINARY');
        $python = match ($python) {
            false, '', '0', 'python3' => 'python3',
            'python' => 'python',
            default => throw new InvalidArgumentException('Native integration requires python or python3 on PATH.'),
        };
        $process = proc_open(
            [$python, __DIR__ . '/Fixtures/grpc-native-server.py', $ready, $tls ? 'tls' : 'cleartext'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            rmdir($directory);

            throw new RuntimeException('Unable to start native gRPC integration server.');
        }

        $pipes = array_values($pipes);
        if (is_resource($pipes[0] ?? null)) {
            fclose($pipes[0]);
            $pipes[0] = null;
        }

        try {
            $port = self::waitForReadyPort($ready, $process, $pipes);
        } catch (\Throwable $exception) {
            self::cleanupStartup($process, $pipes, $directory);

            throw $exception;
        }

        return new self($process, $pipes, $directory, $port, $tls);
    }

    /**
     * @param resource $process
     * @param array<int, resource|null> $pipes
     */
    private static function cleanupStartup(mixed $process, array $pipes, string $directory): void
    {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_terminate($process);
        proc_close($process);
        foreach (talkingBytesFixtureGlob($directory . '/*') as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }

    /**
     * @param resource $process
     * @param array<int, resource|null> $pipes
     *
     * @throws \RuntimeException
     */
    private static function waitForReadyPort(string $ready, mixed $process, array $pipes): int
    {
        $deadline = microtime(true) + 10.0;
        while (!is_file($ready) && microtime(true) < $deadline) {
            if (!proc_get_status($process)['running']) {
                $errorPipe = $pipes[2] ?? null;
                $stderr = is_resource($errorPipe) ? stream_get_contents($errorPipe) : '';

                throw new RuntimeException('Native gRPC integration server exited early: ' . trim((string) $stderr));
            }

            usleep(20_000);
        }

        $decoded = is_file($ready) ? json_decode((string) file_get_contents($ready), true) : null;
        $port = is_array($decoded) ? ($decoded['port'] ?? null) : null;
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Native gRPC integration server did not become ready.');
        }

        return $port;
    }

    public function stop(): void
    {
        foreach ([1, 2] as $index) {
            $pipe = $this->pipes[$index] ?? null;
            $this->pipes[$index] = null;
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                proc_terminate($this->process);
            }
            proc_close($this->process);
            $this->process = null;
        }

        foreach (talkingBytesFixtureGlob($this->directory . '/*') as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }
}

/** @throws \RuntimeException */
function talkingBytesNativeEmptyMessage(): object
{
    $class = 'Google\\Protobuf\\GPBEmpty';

    if (!class_exists($class)) {
        throw new RuntimeException('Native protobuf dependency is unavailable.');
    }

    return (new ReflectionClass(talkingBytesNativeDependency($class)))->newInstance();
}

it('interoperates with real grpc php call objects for all four call shapes', function (): void {
    $emptyClass = 'Google\\Protobuf\\GPBEmpty';

    expect(extension_loaded('grpc'))->toBeTrue();
    expect(class_exists('Grpc\\BaseStub'))->toBeTrue();
    if (!class_exists($emptyClass)) {
        throw new RuntimeException('Native protobuf dependency is unavailable.');
    }

    $server = TalkingBytesNativeGrpcServer::start();

    try {
        $client = $server->client();
        $empty = talkingBytesNativeEmptyMessage();

        $directCall = $server->stub()->Unary($empty, options: ['timeout' => 2_000_000]);
        $directResult = (new ReflectionMethod($directCall, 'wait'))->invoke($directCall);
        Assert::assertIsArray($directResult);
        expect($directResult[0] ?? null)->toBeInstanceOf($empty::class);

        $unary = $client->send(new GrpcRequest(
            method: 'Integration/Unary',
            message: $empty,
            deadlineSeconds: 2.0,
        ));
        expect($unary->successful)->toBeTrue();
        Assert::assertInstanceOf(GrpcResponse::class, $unary->response);
        expect($unary->response->message)->toBeInstanceOf($empty::class);
        expect($unary->response->trailers->first('x-trailer'))->toBe('unary-end');

        $serverMessages = [];
        $serverResult = $client->serverStream(
            new GrpcRequest('Integration/Server', $empty, deadlineSeconds: 2.0),
            static function (mixed $message) use (&$serverMessages): void {
                $serverMessages[] = $message;
            },
        );
        expect($serverResult->successful)->toBeTrue();
        Assert::assertInstanceOf(GrpcResponse::class, $serverResult->response);
        expect($serverMessages)->toHaveCount(2);
        expect($serverMessages[0])->toBeInstanceOf($empty::class);
        expect($serverResult->response->trailers->first('x-trailer'))->toBe('server-end');

        $clientResult = $client->clientStream(
            method: 'Integration/Client',
            messages: [talkingBytesNativeEmptyMessage(), talkingBytesNativeEmptyMessage()],
            deadlineSeconds: 2.0,
        );
        expect($clientResult->successful)->toBeTrue();
        Assert::assertInstanceOf(GrpcResponse::class, $clientResult->response);
        expect($clientResult->response->message)->toBeInstanceOf($empty::class);
        expect($clientResult->response->trailers->first('x-count'))->toBe('2');

        $bidiMessages = [];
        $bidiResult = $client->bidiStream(
            method: 'Integration/Bidi',
            messages: [talkingBytesNativeEmptyMessage(), talkingBytesNativeEmptyMessage()],
            onMessage: static function (mixed $message) use (&$bidiMessages): void {
                $bidiMessages[] = $message;
            },
            deadlineSeconds: 2.0,
        );
        expect($bidiResult->successful)->toBeTrue();
        Assert::assertInstanceOf(GrpcResponse::class, $bidiResult->response);
        expect($bidiMessages)->toHaveCount(2);
        expect($bidiMessages[0])->toBeInstanceOf($empty::class);
        expect($bidiResult->response->trailers->first('x-count'))->toBe('2');
    } finally {
        $server->stop();
    }
});

it('propagates real native grpc deadlines and cancellation cleanup', function (): void {
    $server = TalkingBytesNativeGrpcServer::start();

    try {
        $deadlineResult = $server->client()->serverStream(
            new GrpcRequest('Integration/SlowServer', talkingBytesNativeEmptyMessage(), deadlineSeconds: 0.05),
            static function (mixed $message): void {
                unset($message);
            },
        );
        expect($deadlineResult->successful)->toBeFalse();
        expect($deadlineResult->statusCode)->toBe(4);

        $cancelled = false;
        $messages = 0;
        $signal = CancellationSignal::fromCallable(static function () use (&$cancelled): bool {
            return $cancelled;
        });
        $cancelResult = $server->client($signal)->serverStream(
            new GrpcRequest('Integration/Server', talkingBytesNativeEmptyMessage(), deadlineSeconds: 2.0),
            static function (mixed $message) use (&$cancelled, &$messages): void {
                unset($message);
                $messages++;
                $cancelled = true;
            },
        );

        expect($cancelResult->successful)->toBeFalse();
        expect($cancelResult->error)->toContain('cancelled');
        expect($messages)->toBe(1);
    } finally {
        $server->stop();
    }
});

it('qualifies native grpc TLS trust hostname and unimplemented status', function (): void {
    $root = file_get_contents(__DIR__ . '/../build/grpc-native-tls/ca.pem');
    Assert::assertIsString($root);
    $server = TalkingBytesNativeGrpcServer::start(tls: true);

    try {
        $request = new GrpcRequest('Integration/Unary', talkingBytesNativeEmptyMessage(), deadlineSeconds: 2.0);
        $trusted = $server->client(rootCertificate: $root, host: 'localhost')->send($request);
        expect($trusted->successful)->toBeTrue();
        Assert::assertInstanceOf(GrpcResponse::class, $trusted->response);
        expect($trusted->response->trailers->first('x-trailer'))->toBe('unary-end');

        $untrusted = $server->client(host: 'localhost')->send($request);
        expect($untrusted->successful)->toBeFalse()
            ->and($untrusted->statusCode)->toBe(14);

        $wrongHost = $server->client(rootCertificate: $root)->send($request);
        expect($wrongHost->successful)->toBeFalse()
            ->and($wrongHost->statusCode)->toBe(14);

        $directStub = $server->stub($root, 'localhost');
        $directCall = $directStub->Unimplemented(talkingBytesNativeEmptyMessage(), options: ['timeout' => 2_000_000]);
        $directResult = (new ReflectionMethod($directCall, 'wait'))->invoke($directCall);
        Assert::assertIsArray($directResult);
        $directStatus = $directResult[1] ?? null;
        Assert::assertIsObject($directStatus);
        expect($directStatus->code ?? null)->toBe(12);
        unset($directCall, $directStub);

        $unimplemented = $server->client(rootCertificate: $root, host: 'localhost')->send(
            new GrpcRequest('Integration/Unimplemented', talkingBytesNativeEmptyMessage(), deadlineSeconds: 2.0),
        );
        expect($unimplemented->successful)->toBeFalse()
            ->and($unimplemented->statusCode)->toBe(12);
    } finally {
        $server->stop();
    }
});
