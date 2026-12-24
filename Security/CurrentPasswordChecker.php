<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Security;

use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Xm\SymfonyBundle\Infrastructure\GraphQl\Error\TooManyRequestsError;
use Xm\SymfonyBundle\Model\HasUserIdInterface;
use Xm\SymfonyBundle\Model\UserIdInterface;

/**
 * Checks a signed in user's current password (eg before changing it), with a limit on wrong ones per user: the
 * password_check rate limiter (xm_symfony.password_check). Login throttling doesn't cover these, so without it a
 * signed in session could guess the password at full speed. Use it for every check of a current password, so they all
 * share the one limit.
 */
readonly class CurrentPasswordChecker
{
    public function __construct(
        private UserPasswordHasherInterface $userPasswordHasher,
        private RateLimiterFactoryInterface $passwordCheckLimiter,
    ) {
    }

    /**
     * Not a plain check: a wrong password counts against the user's limit & a right one starts the count again.
     *
     * The limit's counted on the user's ID (HasUserIdInterface::userId()), not their email, which a signed in
     * user may be able to change without their password, starting the count again. It's taken from the user, so a
     * caller can't key it on something else.
     *
     * @throws TooManyRequestsError when the user's used up their wrong passwords, even if this one's right, with
     *                              the seconds until they can try again (retryAfter)
     */
    #[\NoDiscard('it returns false for a wrong password, instead of throwing')]
    public function check(PasswordAuthenticatedUserInterface&HasUserIdInterface $user, #[\SensitiveParameter] string $password): bool
    {
        $limiter = $this->passwordCheckLimiter->create((string) $user->userId());

        // taken before checking (under the limiter's lock), so requests sent at the same time can't all get through;
        // a right password then clears the count, forgiving the earlier wrong ones
        $limit = $limiter->consume();
        if (!$limit->isAccepted()) {
            $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
            $minutes = (int) ceil($retryAfter / 60);

            throw new TooManyRequestsError(
                \sprintf(
                    'Too many incorrect passwords, please try again in %d %s.',
                    $minutes,
                    1 === $minutes ? 'minute' : 'minutes',
                ),
                retryAfter: $retryAfter,
            );
        }

        if (!$this->userPasswordHasher->isPasswordValid($user, $password)) {
            return false;
        }

        $limiter->reset();

        return true;
    }

    /**
     * Starts the user's count again, for when their password's changed without their current one (eg reset by email
     * or by an admin): otherwise the new password's refused until the window's passed.
     */
    public function reset(UserIdInterface $userId): void
    {
        $this->passwordCheckLimiter->create((string) $userId)->reset();
    }
}
