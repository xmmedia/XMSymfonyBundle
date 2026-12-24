<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\Security;

use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Xm\SymfonyBundle\Infrastructure\GraphQl\Error\TooManyRequestsError;
use Xm\SymfonyBundle\Model\HasUserIdInterface;
use Xm\SymfonyBundle\Security\CurrentPasswordChecker;
use Xm\SymfonyBundle\Test\BaseTestCase;
use Xm\SymfonyBundle\Test\FakeUserId;

class CurrentPasswordCheckerTest extends BaseTestCase
{
    public function testFiveIncorrectPasswordsUseUpTheLimit(): void
    {
        $checker = $this->checker(array_fill(0, 5, false));
        $user = $this->user();

        for ($i = 0; $i < 5; ++$i) {
            $this->assertFalse($checker->check($user, $this->faker()->password()));
        }

        $this->expectException(TooManyRequestsError::class);
        $this->expectExceptionMessageMatches('/^Too many incorrect passwords, please try again in \d+ minutes\.$/');

        // the hasher's only called 5 times: the 6th isn't checked, so even the right password's refused
        $_ = $checker->check($user, $this->faker()->password());
    }

    public function testSaysOneMinuteWhenThatsAllThatsLeft(): void
    {
        $checker = $this->checker(array_fill(0, 5, false), '30 seconds');
        $user = $this->user();

        for ($i = 0; $i < 5; ++$i) {
            $this->assertFalse($checker->check($user, $this->faker()->password()));
        }

        $this->expectException(TooManyRequestsError::class);
        $this->expectExceptionMessageMatches('/^Too many incorrect passwords, please try again in 1 minute\.$/');

        $_ = $checker->check($user, $this->faker()->password());
    }

    public function testSaysHowManySecondsUntilItCanBeTriedAgain(): void
    {
        $checker = $this->checker(array_fill(0, 5, false));
        $user = $this->user();

        for ($i = 0; $i < 5; ++$i) {
            $this->assertFalse($checker->check($user, $this->faker()->password()));
        }

        try {
            $_ = $checker->check($user, $this->faker()->password());
            $this->fail('No TooManyRequestsError');
        } catch (TooManyRequestsError $e) {
            // a sliding window can say up to 2 intervals
            $this->assertGreaterThan(0, $e->retryAfter);
            $this->assertLessThanOrEqual(2 * 15 * 60, $e->retryAfter);
            $this->assertSame(['code' => 'TOO_MANY_REQUESTS', 'retryAfter' => $e->retryAfter], $e->getExtensions());
        }
    }

    public function testTheRightPasswordStartsTheCountAgain(): void
    {
        $checker = $this->checker([...array_fill(0, 4, false), true, ...array_fill(0, 5, false)]);
        $user = $this->user();

        for ($i = 0; $i < 4; ++$i) {
            $this->assertFalse($checker->check($user, $this->faker()->password()));
        }
        $this->assertTrue($checker->check($user, $this->faker()->password()));
        for ($i = 0; $i < 5; ++$i) {
            $this->assertFalse($checker->check($user, $this->faker()->password()));
        }
    }

    public function testResetStartsTheCountAgain(): void
    {
        $checker = $this->checker([...array_fill(0, 5, false), true]);
        $user = $this->user();

        for ($i = 0; $i < 5; ++$i) {
            $this->assertFalse($checker->check($user, $this->faker()->password()));
        }
        $checker->reset($user->userId());

        $this->assertTrue($checker->check($user, $this->faker()->password()));
    }

    public function testEachUserHasTheirOwnLimit(): void
    {
        $checker = $this->checker([...array_fill(0, 5, false), true]);
        $user = $this->user();

        for ($i = 0; $i < 5; ++$i) {
            $this->assertFalse($checker->check($user, $this->faker()->password()));
        }

        $this->assertTrue($checker->check($this->user(), $this->faker()->password()));
    }

    /**
     * The checker's key is the user's own ID: there's no way to pass another.
     */
    public function testTheLimitFollowsTheUsersOwnId(): void
    {
        $checker = $this->checker(array_fill(0, 5, false));
        $userId = FakeUserId::generate();

        for ($i = 0; $i < 5; ++$i) {
            // a new object each time, as each request loads the user again
            $this->assertFalse($checker->check($this->user($userId), $this->faker()->password()));
        }

        $this->expectException(TooManyRequestsError::class);
        $_ = $checker->check($this->user($userId), $this->faker()->password());
    }

    private function user(?FakeUserId $userId = null): PasswordAuthenticatedUserInterface&HasUserIdInterface
    {
        $user = \Mockery::mock(PasswordAuthenticatedUserInterface::class, HasUserIdInterface::class);
        $user->shouldReceive('userId')->andReturn($userId ?? FakeUserId::generate());

        return $user;
    }

    /**
     * @param list<bool> $results what the hasher returns, in order
     */
    private function checker(array $results, string $interval = '15 minutes'): CurrentPasswordChecker
    {
        $userPasswordHasher = \Mockery::mock(UserPasswordHasherInterface::class);
        $userPasswordHasher->shouldReceive('isPasswordValid')
            ->times(\count($results))
            ->andReturn(...$results);

        return new CurrentPasswordChecker(
            $userPasswordHasher,
            new RateLimiterFactory(
                ['id' => 'password_check', 'policy' => 'sliding_window', 'limit' => 5, 'interval' => $interval],
                new InMemoryStorage(),
            ),
        );
    }
}
