<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\GraphQl\Error;

/**
 * What was asked for is refused, because of what was entered or a business rule (eg the invoice is closed), & the page
 * only has to show why. The message is shown to the user, so write it for them. When the page has to do something else
 * about it, use an error with its own code.
 */
class UserInputError extends CodedUserError
{
    #[\Override]
    public function errorCode(): string
    {
        return 'BAD_USER_INPUT';
    }

    #[\Override]
    public function userPresentableMessage(): string
    {
        return $this->getMessage();
    }
}
