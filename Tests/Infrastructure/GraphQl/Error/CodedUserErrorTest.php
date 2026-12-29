<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\Infrastructure\GraphQl\Error;

use GraphQL\Error\Error;
use GraphQL\Error\FormattedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Xm\SymfonyBundle\EventSubscriber\GraphQlErrorSubscriber;
use Xm\SymfonyBundle\Infrastructure\GraphQl\Error\CodedUserError;
use Xm\SymfonyBundle\Infrastructure\GraphQl\Error\ForbiddenError;
use Xm\SymfonyBundle\Infrastructure\GraphQl\Error\LinkExpiredError;
use Xm\SymfonyBundle\Infrastructure\GraphQl\Error\NotFoundError;
use Xm\SymfonyBundle\Infrastructure\GraphQl\Error\TooManyRequestsError;
use Xm\SymfonyBundle\Infrastructure\GraphQl\Error\UserInputError;
use Xm\SymfonyBundle\Test\BaseTestCase;

class CodedUserErrorTest extends BaseTestCase
{
    /**
     * @param class-string<CodedUserError> $class
     */
    #[DataProvider('errorProvider')]
    public function testCodeSent(string $class, string $code): void
    {
        $message = $this->faker()->sentence();
        $previous = new \Exception($this->faker()->sentence());

        $exception = new $class($message, $previous);

        $this->assertSame($code, $exception->errorCode());
        $this->assertSame($previous, $exception->getPrevious());

        $formatted = FormattedError::createFromException(new Error($message, previous: $exception));

        $this->assertSame($message, $formatted['message']);
        $this->assertSame(['code' => $code], $formatted['extensions']);
    }

    public function testTooManyRequestsSendsRetryAfter(): void
    {
        $message = $this->faker()->sentence();
        $retryAfter = $this->faker()->numberBetween(1, 900);

        $exception = new TooManyRequestsError($message, retryAfter: $retryAfter);

        $formatted = FormattedError::createFromException(new Error($message, previous: $exception));

        $this->assertSame(['code' => 'TOO_MANY_REQUESTS', 'retryAfter' => $retryAfter], $formatted['extensions']);
    }

    public function testUserInputErrorSendsItsMessageForTheUser(): void
    {
        $message = $this->faker()->sentence();
        $previous = new \Exception($this->faker()->sentence());

        $exception = new UserInputError($message, $previous);

        $this->assertSame($previous, $exception->getPrevious());

        $formatted = FormattedError::createFromException(new Error($message, previous: $exception));

        $this->assertSame($message, $formatted['message']);
        $this->assertSame(
            ['code' => 'BAD_USER_INPUT', 'userPresentableMessage' => $message],
            $formatted['extensions'],
        );
    }

    public function testTheUsersMessageCanDifferFromTheMessage(): void
    {
        $message = $this->faker()->unique()->sentence();
        $userPresentableMessage = $this->faker()->unique()->sentence();

        $exception = new class($message, $userPresentableMessage) extends CodedUserError {
            public function __construct(string $message, private readonly string $forUser)
            {
                parent::__construct($message);
            }

            #[\Override]
            public function errorCode(): string
            {
                return 'TEST';
            }

            #[\Override]
            public function userPresentableMessage(): string
            {
                return $this->forUser;
            }
        };

        $formatted = FormattedError::createFromException(new Error($message, previous: $exception));

        $this->assertSame($message, $formatted['message']);
        $this->assertSame(
            ['code' => 'TEST', 'userPresentableMessage' => $userPresentableMessage],
            $formatted['extensions'],
        );
    }

    public function testForbiddenErrorDefaultsToTheAccessDeniedMessage(): void
    {
        $this->assertSame(GraphQlErrorSubscriber::ACCESS_DENIED_MESSAGE, new ForbiddenError()->getMessage());
    }

    public static function errorProvider(): \Generator
    {
        yield 'not found' => [NotFoundError::class, 'NOT_FOUND'];
        yield 'forbidden' => [ForbiddenError::class, 'FORBIDDEN'];
        yield 'link expired' => [LinkExpiredError::class, 'LINK_EXPIRED'];
        yield 'too many requests' => [TooManyRequestsError::class, 'TOO_MANY_REQUESTS'];
    }
}
