<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Auth;

use Infocyph\TalkingBytes\Http\HttpRequest;
use InvalidArgumentException;

final readonly class BearerTokenAuth implements AuthenticatorInterface
{
    /** @throws InvalidArgumentException */
    public function __construct(#[\SensitiveParameter] private string $token)
    {
        if (trim($this->token) === '') {
            throw new InvalidArgumentException('Bearer token must not be empty.');
        }
    }

    /** @throws InvalidArgumentException */
    #[\Override]
    public function apply(HttpRequest $request): HttpRequest
    {
        return $request->markSensitiveHeader('Authorization')->header('Authorization', 'Bearer ' . $this->token);
    }
}
