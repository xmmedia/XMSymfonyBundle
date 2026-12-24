<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\EventSourcing\Aggregate;

use Xm\SymfonyBundle\EventSourcing\AggregateChanged;

trait EventProducerTrait
{
    /**
     * Current version.
     */
    protected int $version = 0;

    /**
     * List of events that are not committed to the EventStore.
     *
     * @var AggregateChanged[]
     */
    protected array $recordedEvents = [];

    /**
     * Get pending events and reset stack.
     *
     * @return AggregateChanged[]
     */
    #[\NoDiscard('the events are removed from the aggregate')]
    protected function popRecordedEvents(): array
    {
        $pendingEvents = $this->recordedEvents;

        $this->recordedEvents = [];

        return $pendingEvents;
    }

    /**
     * Record an aggregate changed event.
     */
    protected function recordThat(AggregateChanged $event): void
    {
        ++$this->version;

        $this->recordedEvents[] = $event->withVersion($this->version);

        $this->apply($event);
    }

    abstract protected function aggregateId(): string;

    /**
     * Apply given event.
     */
    abstract protected function apply(AggregateChanged $event): void;
}
