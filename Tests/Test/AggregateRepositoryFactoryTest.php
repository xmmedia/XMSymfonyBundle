<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\Test;

use Xm\SymfonyBundle\EventSourcing\Aggregate\AggregateRepository;
use Xm\SymfonyBundle\Test\AggregateRepositoryFactory;
use Xm\SymfonyBundle\Test\BaseTestCase;
use Xm\SymfonyBundle\Tests\EventSourcing\Fixture\Counter;
use Xm\SymfonyBundle\Tests\EventSourcing\Fixture\CounterWasIncremented;
use Xm\SymfonyBundle\Util\Tests\AggregateRepositoryFactory as DeprecatedAggregateRepositoryFactory;

class AggregateRepositoryFactoryTest extends BaseTestCase
{
    use AggregateRepositoryFactory;

    public function testGetLoadsOnlyTheAggregatesEvents(): void
    {
        $repository = $this->getRepository(AggregateRepository::class, Counter::class);

        $one = Counter::start($this->faker()->uuid());
        $one->increment();

        $two = Counter::start($this->faker()->uuid());
        $two->increment();
        $two->increment();

        $repository->saveAggregateRoot($one);
        $repository->saveAggregateRoot($two);
        $repository->clearIdentityMap();

        $fetched = $repository->getAggregateRoot($one->id());

        $this->assertInstanceOf(Counter::class, $fetched);
        $this->assertNotSame($one, $fetched);
        $this->assertSame($one->id(), $fetched->id());
        $this->assertSame(1, $fetched->count());
        $this->assertSame(2, $repository->getAggregateRoot($two->id())->count());
    }

    public function testGetDoesntExist(): void
    {
        $repository = $this->getRepository(AggregateRepository::class, Counter::class);
        $repository->saveAggregateRoot(Counter::start($this->faker()->uuid()));

        $this->assertNull($repository->getAggregateRoot($this->faker()->uuid()));
    }

    public function testGetAggregateRootEventsByName(): void
    {
        $repository = $this->getRepository(AggregateRepository::class, Counter::class);

        $counter = Counter::start($this->faker()->uuid());
        $counter->increment();
        $counter->increment();

        $other = Counter::start($this->faker()->uuid());
        $other->increment();

        $repository->saveAggregateRoot($counter);
        $repository->saveAggregateRoot($other);

        $this->assertCount(3, iterator_to_array($repository->getAggregateRootEvents($counter->id())));

        $events = iterator_to_array(
            $repository->getAggregateRootEvents($counter->id(), CounterWasIncremented::class),
        );
        $this->assertCount(2, $events);
        $this->assertContainsOnlyInstancesOf(CounterWasIncremented::class, $events);
    }

    public function testDeprecatedAlias(): void
    {
        $test = new class {
            use DeprecatedAggregateRepositoryFactory; // @phpstan-ignore traitUse.deprecatedTrait

            public function repository(): AggregateRepository
            {
                return $this->getRepository(AggregateRepository::class, Counter::class);
            }
        };

        $this->assertInstanceOf(AggregateRepository::class, $test->repository());
    }
}
