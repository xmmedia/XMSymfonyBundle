<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\EventSourcing\Fixture;

use Xm\SymfonyBundle\EventSourcing\Aggregate\AggregateRoot;
use Xm\SymfonyBundle\EventSourcing\AggregateChanged;

final class Counter extends AggregateRoot
{
    private string $id;

    private int $count = 0;

    public static function start(string $id): self
    {
        $self = new self();
        $self->recordThat(CounterWasStarted::occur($id));

        return $self;
    }

    public function increment(): void
    {
        $this->recordThat(CounterWasIncremented::occur($this->id));
    }

    public function id(): string
    {
        return $this->id;
    }

    public function count(): int
    {
        return $this->count;
    }

    #[\Override]
    protected function aggregateId(): string
    {
        return $this->id;
    }

    #[\Override]
    protected function apply(AggregateChanged $event): void
    {
        match ($event::class) {
            CounterWasStarted::class     => $this->id = $event->aggregateId(),
            CounterWasIncremented::class => ++$this->count,
        };
    }
}
