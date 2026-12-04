<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Core\Result\CommunicationResult;
use Infocyph\TalkingBytes\Http\Contract\HttpMiddleware;
use Infocyph\TalkingBytes\Http\Contract\HttpTransport;
use Infocyph\TalkingBytes\Http\HttpPipeline;
use Infocyph\TalkingBytes\Http\HttpRequest;

it('runs the typed HTTP middleware pipeline in order', function (): void {
    $events = [];
    $record = static function (string $event) use (&$events): void {
        $events[] = $event;
    };
    $transport = new class($record) implements HttpTransport {
        /** @param Closure(string): void $record */
        public function __construct(private Closure $record) {}
        #[\Override]
        public function send(HttpRequest $request): CommunicationResult
        {
            ($this->record)('transport');

            return CommunicationResult::success(response: $request);
        }
    };
    $middleware = static function (string $name) use ($record): HttpMiddleware {
        return new class($name, $record) implements HttpMiddleware {
            /** @param Closure(string): void $record */
            public function __construct(private string $name, private Closure $record) {}
            #[\Override]
            public function handle(HttpRequest $request, Closure $next): CommunicationResult
            {
                ($this->record)($this->name . '.before');
                $result = $next($request);
                ($this->record)($this->name . '.after');

                return $result;
            }
        };
    };

    $pipeline = new HttpPipeline($transport, [
        $middleware('first'),
        $middleware('second'),
    ]);
    $result = $pipeline->send(HttpRequest::get('https://example.com'));

    expect($result->successful)->toBeTrue()
        ->and($events)->toBe([
            'first.before',
            'second.before',
            'transport',
            'second.after',
            'first.after',
        ]);
});
