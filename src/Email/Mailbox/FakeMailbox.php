<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\Mailbox;

use Infocyph\TalkingBytes\Email\Parser\EmailParser;

final readonly class FakeMailbox
{
    public function __construct(
        public Mailbox $mailbox,
        public FakeMailboxTransport $transport,
    ) {}

    /**
     * @throws \InvalidArgumentException
     *
     * @throws \Infocyph\TalkingBytes\Email\Exception\EmailParseException
     */
    public static function new(?EmailParser $parser = null): self
    {
        $transport = new FakeMailboxTransport();

        return new self(new Mailbox($transport, $parser), $transport);
    }
}
