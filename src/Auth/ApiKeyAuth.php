<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Auth;

use Infocyph\TalkingBytes\Http\HttpRequest;
use Infocyph\TalkingBytes\Http\Support\HeaderBag;
use InvalidArgumentException;

final readonly class ApiKeyAuth implements AuthenticatorInterface
{
    /** @throws InvalidArgumentException */
    public function __construct(
        private string $key,
        #[\SensitiveParameter]
        private string $value,
        private bool $inQuery = false,
    ) {
        if (trim($this->key) === '') {
            throw new InvalidArgumentException('API key name must not be empty.');
        }

        if ($this->value === '') {
            throw new InvalidArgumentException('API key value must not be empty.');
        }

        if (!$this->inQuery) {
            HeaderBag::assertValidHeaderName($this->key);
        }
    }

    /** @throws InvalidArgumentException */
    #[\Override]
    public function apply(HttpRequest $request): HttpRequest
    {
        if ($this->inQuery) {
            return $request->markSensitiveQuery($this->key)->query($this->key, $this->value);
        }

        return $request->markSensitiveHeader($this->key)->header($this->key, $this->value);
    }
}
