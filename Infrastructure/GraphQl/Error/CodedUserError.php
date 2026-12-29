<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\GraphQl\Error;

use GraphQL\Error\ProvidesExtensions;
use Overblog\GraphQLBundle\Error\UserError;

/**
 * A UserError sent with its code in extensions.code (Apollo style), for the frontend to check.
 * The message is for developers. Text the frontend can show as is comes from userPresentableMessage(), sent in
 * extensions.userPresentableMessage.
 */
abstract class CodedUserError extends UserError implements ProvidesExtensions
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    abstract public function errorCode(): string;

    /**
     * Text written for the user, or null when the frontend words the error itself (from the code). Return
     * $this->getMessage() when the message is written for them.
     */
    public function userPresentableMessage(): ?string
    {
        return null;
    }

    #[\Override]
    public function getExtensions(): array
    {
        $extensions = ['code' => $this->errorCode()];

        $userPresentableMessage = $this->userPresentableMessage();
        if (null !== $userPresentableMessage) {
            $extensions['userPresentableMessage'] = $userPresentableMessage;
        }

        return $extensions;
    }
}
