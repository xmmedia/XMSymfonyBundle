<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Model;

/**
 * A user's ID, for the bundles' classes that count or store things per user (eg CurrentPasswordChecker): something
 * that never changes for the user, so not their email. A project's UserId implements it.
 */
interface UserIdInterface extends ValueObject, \Stringable
{
}
