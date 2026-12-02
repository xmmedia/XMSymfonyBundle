<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\GraphQl\Query;

use Overblog\GraphQLBundle\Definition\Resolver\QueryInterface;
use Xm\SymfonyBundle\Infrastructure\Service\EmailSuppressionCheckerInterface;
use Xm\SymfonyBundle\Model\Email;

/**
 * @phpstan-import-type EmailSuppressionResult from EmailSuppressionCheckerInterface
 */
final readonly class EmailSuppressionQuery implements QueryInterface
{
    public function __construct(private EmailSuppressionCheckerInterface $suppressionChecker)
    {
    }

    /**
     * @return EmailSuppressionResult
     */
    public function __invoke(string $email): array
    {
        return $this->suppressionChecker->check(Email::fromString($email));
    }
}
