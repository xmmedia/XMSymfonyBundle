<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Util\Tests;

class_alias(\Xm\SymfonyBundle\Test\AggregateRepositoryFactory::class, 'Xm\SymfonyBundle\Util\Tests\AggregateRepositoryFactory');

if (false) {
    /**
     * @deprecated since xm/symfony-bundle 2.3, use \Xm\SymfonyBundle\Test\AggregateRepositoryFactory instead
     */
    trait AggregateRepositoryFactory
    {
        use \Xm\SymfonyBundle\Test\AggregateRepositoryFactory;
    }
}
