<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Tests;

use Infocyph\TalkingBytes\Benchmarks\EmailBench;
use Infocyph\TalkingBytes\Benchmarks\GrpcBench;
use Infocyph\TalkingBytes\Benchmarks\HttpBench;
use Infocyph\TalkingBytes\Benchmarks\LargeEmailBench;
use Infocyph\TalkingBytes\Benchmarks\ResilienceBench;
use Infocyph\TalkingBytes\Benchmarks\WebhookBench;
use Infocyph\TalkingBytes\Http\Testing\FakeHttpTransport;
use Throwable;

require_once __DIR__ . '/../benchmarks/EmailBench.php';
require_once __DIR__ . '/../benchmarks/GrpcBench.php';
require_once __DIR__ . '/../benchmarks/HttpBench.php';
require_once __DIR__ . '/../benchmarks/LargeEmailBench.php';
require_once __DIR__ . '/../benchmarks/ResilienceBench.php';
require_once __DIR__ . '/../benchmarks/WebhookBench.php';

it('executes Email benchmark subjects before timing qualification', function (): void {
    expect(static function (): void {
        $bench = new EmailBench();
        $bench->benchBuildRawEmail();
        $bench->benchBuildRawEmailToStream();
        expect($bench->benchFakeMailboxAdapter()->messages)->toBe(1);
        $bench->benchFakeSend();
        $bench->benchNullSend();
        $bench->benchParseMultipartEmail();
        $bench->benchPrepareEmail();
    })->not->toThrow(Throwable::class);
});

it('executes Grpc benchmark subjects before timing qualification', function (): void {
    expect(static function (): void {
        $bench = new GrpcBench();
        $bench->benchGeneratedStubInvocation();
        $bench->benchHostAcceptedExchangeBridge();
        $bench->benchInboundDispatch();
        $bench->benchRequestAndMetadata();
        $bench->benchRetryMiddlewareSuccessPath();
        $bench->benchUnaryDispatch();
    })->not->toThrow(Throwable::class);
});

it('executes Http benchmark subjects before timing qualification', function (): void {
    expect(static function (): void {
        $bench = new HttpBench();
        $bench->benchApplyAuthenticators();
        expect($bench->benchBuildUrl())->toStartWith('https://');
        $bench->benchCookieEnabledFakeSend();
        $bench->benchFakeTransportSend();
        $bench->benchHeaderBag();
        $bench->benchImmutableClientConstruction();
        $bench->benchMiddlewarePipeline();
        $bench->benchOrderedQueryParams();
        $bench->benchPrepareRequest();
        $bench->benchResolvedFactoryConstruction();
        $bench->benchResolvedTypedFactoryConstruction();
        $bench->benchRunwireBoundFactoryConstruction();
        $bench->benchRunwireBoundResolvedFactoryConstruction();
        $client = $bench->benchUnboundFactoryConstruction()->fromArray([], new FakeHttpTransport());
        expect($client->hasRetryMiddleware())->toBeFalse();
    })->not->toThrow(Throwable::class);
});

it('executes LargeEmail benchmark subjects before timing qualification', function (): void {
    expect(static function (): void {
        $bench = new LargeEmailBench();
        $bench->benchBuildOneMegabyteEmailToStream();
        $bench->benchBuildTenMegabyteEmailToStream();
        $bench->benchBuildTwentyFiveMegabyteEmailToStream();
        $bench->benchParseBase64Attachment();
    })->not->toThrow(Throwable::class);
});

it('executes Resilience benchmark subjects before timing qualification', function (): void {
    expect(static function (): void {
        $bench = new ResilienceBench();
        $bench->benchClosedCircuit();
        $bench->benchTokenBucket();
    })->not->toThrow(Throwable::class);
});

it('executes Webhook benchmark subjects before timing qualification', function (): void {
    expect(static function (): void {
        $bench = new WebhookBench();
        $bench->benchDuplicateRejection();
        $bench->benchParseSignature();
        $bench->benchReplayClaim();
        $bench->benchSignWebhook();
        $bench->benchVerificationAndReplayClaim();
        $bench->benchVerifyWebhook();
    })->not->toThrow(Throwable::class);
});
