<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Core\Event\CommunicationEventBus;
use Infocyph\TalkingBytes\Core\Event\CallableEventDispatcher;
use Infocyph\TalkingBytes\Http\HttpClient;
use Infocyph\TalkingBytes\Http\Testing\FakeHttpTransport;
use Infocyph\TalkingBytes\Webhook\Webhook;
use Infocyph\TalkingBytes\Webhook\Support\WebhookHeaders;
use Infocyph\TalkingBytes\Webhook\WebhookMessage;
use PHPUnit\Framework\Assert;

it('does not leak webhook secret, raw payload, or signature in event payloads', function (): void {
    $events = [];
    $dispatcher = new CallableEventDispatcher(static function (string $event, array $payload) use (&$events): void {
        if (str_starts_with($event, 'webhook.')) {
            $events[] = ['event' => $event, 'payload' => $payload];
        }
    });

    $secret = 'whsec_super_secret';
    $rawPayload = '{"order_id":1001,"token":"payload-secret"}';

    $transport = new FakeHttpTransport();
    $sender = Webhook::sender(HttpClient::using($transport), $dispatcher)->withSecret($secret);

    $delivery = $sender->send(
        WebhookMessage::new('order.created')
            ->url('https://hooks.example.test/orders?token=url-secret')
            ->rawJsonPayload($rawPayload),
    );

    $sent = $transport->sentRequests();
    expect($sent)->toHaveCount(1);

    $signatureHeader = $sent[0]->headers->get(WebhookHeaders::SIGNATURE);
    $event = $sent[0]->headers->get(WebhookHeaders::EVENT);
    $deliveryId = $sent[0]->headers->get(WebhookHeaders::DELIVERY);
    Assert::assertIsString($signatureHeader);
    Assert::assertIsString($event);
    Assert::assertIsString($deliveryId);

    // Trigger verifier events as well.
    $verified = Webhook::verifier($secret, events: $dispatcher)->verifyResult(
        $rawPayload,
        $signatureHeader,
        event: $event,
        deliveryId: $deliveryId,
    );
    expect($verified->valid)->toBeTrue();
    Webhook::verifier($secret, events: $dispatcher)->verifyResult($rawPayload, 't=1,v1=not-a-real-signature');

    expect($delivery->result->successful)->toBeTrue()
        ->and($events)->not->toBeEmpty();

    foreach ($events as $captured) {
        $encoded = json_encode($captured['payload'], JSON_THROW_ON_ERROR);

        expect($encoded)->not->toContain($secret)
            ->not->toContain($rawPayload)
            ->not->toContain($signatureHeader)
            ->not->toContain('payload-secret')
            ->not->toContain('url-secret');
    }
});
