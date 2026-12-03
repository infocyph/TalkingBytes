<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\ValueObject;

use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, InboundEmailAddress>
 */
final readonly class EmailAddressList implements Countable, IteratorAggregate
{
    /**
     * @param list<InboundEmailAddress> $addresses
     */
    public function __construct(private array $addresses = []) {}

    /**
     * @return list<InboundEmailAddress>
     */
    public function all(): array
    {
        return $this->addresses;
    }

    #[\Override]
    public function count(): int
    {
        return count($this->addresses);
    }

    public function first(): ?InboundEmailAddress
    {
        return $this->addresses[0] ?? null;
    }

    /**
     * @return Traversable<int, InboundEmailAddress>
     */
    #[\Override]
    public function getIterator(): Traversable
    {
        yield from $this->addresses;
    }
}
