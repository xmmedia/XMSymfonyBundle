<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\GraphQl\Error;

/**
 * With $retryAfter (seconds until it can be tried again), it's sent in extensions.retryAfter, so the frontend can
 * say how long to wait in its own words.
 */
class TooManyRequestsError extends CodedUserError
{
    public function __construct(string $message, ?\Throwable $previous = null, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message, $previous);
    }

    #[\Override]
    public function errorCode(): string
    {
        return 'TOO_MANY_REQUESTS';
    }

    #[\Override]
    public function getExtensions(): array
    {
        if (null === $this->retryAfter) {
            return parent::getExtensions();
        }

        return [...parent::getExtensions(), 'retryAfter' => $this->retryAfter];
    }
}
