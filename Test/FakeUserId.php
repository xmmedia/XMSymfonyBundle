<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Test;

use Xm\SymfonyBundle\Model\UserIdInterface;
use Xm\SymfonyBundle\Model\UuidId;
use Xm\SymfonyBundle\Model\UuidIdGeneratable;
use Xm\SymfonyBundle\Model\UuidInterface;

final readonly class FakeUserId implements UserIdInterface, UuidInterface
{
    use UuidId;
    use UuidIdGeneratable;
}
