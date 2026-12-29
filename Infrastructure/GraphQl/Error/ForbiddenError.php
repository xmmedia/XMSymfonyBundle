<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\GraphQl\Error;

use Xm\SymfonyBundle\EventSubscriber\GraphQlErrorSubscriber;

/**
 * For a resolver that refuses a signed in user itself. A field's `access` expression doesn't need it: the subscriber
 * sets the code.
 */
class ForbiddenError extends CodedUserError
{
    public function __construct(
        string $message = GraphQlErrorSubscriber::ACCESS_DENIED_MESSAGE,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }

    #[\Override]
    public function errorCode(): string
    {
        return GraphQlErrorSubscriber::FORBIDDEN;
    }
}
