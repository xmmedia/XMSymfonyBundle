<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Model;

/**
 * Something (usually the security user) that has a user's ID, for code in the bundles that needs one that doesn't
 * change, eg a limit counted per user. Symfony's UserInterface only has the identifier the user's loaded by, which
 * is usually the email.
 */
interface HasUserIdInterface
{
    public function userId(): UserIdInterface;
}
