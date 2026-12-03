<?php

declare(strict_types=1);

use Infocyph\TalkingBytes\Benchmarks\EmailBench;
use Infocyph\TalkingBytes\Benchmarks\GrpcBench;
use Infocyph\TalkingBytes\Benchmarks\HttpBench;
use Infocyph\TalkingBytes\Benchmarks\LargeEmailBench;
use Infocyph\TalkingBytes\Benchmarks\ResilienceBench;
use Infocyph\TalkingBytes\Benchmarks\WebhookBench;

require_once __DIR__ . '/../benchmarks/EmailBench.php';
require_once __DIR__ . '/../benchmarks/GrpcBench.php';
require_once __DIR__ . '/../benchmarks/HttpBench.php';
require_once __DIR__ . '/../benchmarks/LargeEmailBench.php';
require_once __DIR__ . '/../benchmarks/ResilienceBench.php';
require_once __DIR__ . '/../benchmarks/WebhookBench.php';

it('executes representative benchmark subjects before timing qualification', function (): void {
    expect(static function (): void {
        new EmailBench()->benchBuildRawEmail();
        new GrpcBench()->benchUnaryDispatch();
        new HttpBench()->benchPrepareRequest();
        new LargeEmailBench()->benchBuildOneMegabyteEmailToStream();
        new ResilienceBench()->benchClosedCircuit();
        new WebhookBench()->benchVerificationAndReplayClaim();
    })->not->toThrow(Throwable::class);
});
