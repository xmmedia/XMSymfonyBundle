<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\Service;

use Carbon\CarbonImmutable;
use Xm\SymfonyBundle\Model\Email;

/**
 * @phpstan-type EmailSuppressionResult array{
 *     suppressed: bool,
 *     reason: string|null,
 *     reasonHuman: string|null,
 *     dateAdded: CarbonImmutable|null,
 *     espUrl: string|null,
 * }
 */
interface EmailSuppressionCheckerInterface
{
    /**
     * @return EmailSuppressionResult
     */
    #[\NoDiscard('it returns whether the email is suppressed, instead of throwing')]
    public function check(Email $email): array;
}
