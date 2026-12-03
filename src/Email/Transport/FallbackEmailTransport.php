<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\Transport;

use Infocyph\TalkingBytes\Core\Result\CommunicationResult;
use Infocyph\TalkingBytes\Core\Support\CancellationSignal;
use Infocyph\TalkingBytes\Core\Support\OperationDeadline;
use Infocyph\TalkingBytes\Email\EmailMessage;

final readonly class FallbackEmailTransport implements EmailTransport
{
    private CompositeEmailTransport $composite;

    /**
     * @param list<EmailTransport> $fallbackTransports
     */
    public function __construct(
        EmailTransport $primaryTransport,
        array $fallbackTransports = [],
        ?CancellationSignal $cancellation = null,
        ?OperationDeadline $deadline = null,
    ) {
        $this->composite = new CompositeEmailTransport(
            $primaryTransport,
            $fallbackTransports,
            $cancellation,
            $deadline,
        );
    }

    #[\Override]
    public function send(EmailMessage $message): CommunicationResult
    {
        return $this->composite->send($message);
    }
}
