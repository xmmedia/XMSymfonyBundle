<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\EventSourcing;

use Prooph\EventStore\Metadata\MetadataMatcher;
use Prooph\EventStore\Pdo\Projection\PdoEventStoreReadModelProjector;
use Prooph\EventStore\Projection\MetadataAwareReadModelProjector;
use Prooph\EventStore\Projection\ReadModel;
use Prooph\EventStore\Projection\ReadModelProjector;

/**
 * Prooph's projector (which is final), with run() changed to release its lock when it fails before it's loaded the first
 * events. Prooph's releaseLock() is passed $loadedEvents, which isn't set before then, so that fails instead, & every
 * other run waits for the lock to expire.
 *
 * Can be removed once it's fixed in Prooph: https://github.com/prooph/pdo-event-store/issues/264
 */
final readonly class MySqlReadModelProjector implements MetadataAwareReadModelProjector
{
    public function __construct(
        private PdoEventStoreReadModelProjector $projector,
        private \PDO $connection,
        private string $projectionsTable,
    ) {
    }

    #[\Override]
    public function run(bool $keepRunning = true): void
    {
        try {
            $this->projector->run($keepRunning);
        } catch (\Throwable $e) {
            $this->releaseOwnLock();

            // Prooph's undefined $loadedEvents: a warning (thrown in debug), then a TypeError
            if (str_contains($e->getMessage(), 'loadedEvents') && null !== $e->getPrevious()) {
                throw $e->getPrevious();
            }

            throw $e;
        }
    }

    #[\Override]
    public function init(\Closure $callback): ReadModelProjector
    {
        $this->projector->init($callback);

        return $this;
    }

    #[\Override]
    public function fromStream(string $streamName): ReadModelProjector
    {
        $this->projector->fromStream($streamName);

        return $this;
    }

    #[\Override]
    public function fromStreams(string ...$streamNames): ReadModelProjector
    {
        $this->projector->fromStreams(...$streamNames);

        return $this;
    }

    #[\Override]
    public function fromCategory(string $name): ReadModelProjector
    {
        $this->projector->fromCategory($name);

        return $this;
    }

    #[\Override]
    public function fromCategories(string ...$names): ReadModelProjector
    {
        $this->projector->fromCategories(...$names);

        return $this;
    }

    #[\Override]
    public function fromAll(): ReadModelProjector
    {
        $this->projector->fromAll();

        return $this;
    }

    #[\Override]
    public function when(array $handlers): ReadModelProjector
    {
        $this->projector->when($handlers);

        return $this;
    }

    #[\Override]
    public function whenAny(\Closure $handler): ReadModelProjector
    {
        $this->projector->whenAny($handler);

        return $this;
    }

    #[\Override]
    public function withMetadataMatcher(?MetadataMatcher $metadataMatcher = null): MetadataAwareReadModelProjector
    {
        $this->projector->withMetadataMatcher($metadataMatcher);

        return $this;
    }

    #[\Override]
    public function reset(): void
    {
        $this->projector->reset();
    }

    #[\Override]
    public function stop(): void
    {
        $this->projector->stop();
    }

    #[\Override]
    public function getState(): array
    {
        return $this->projector->getState();
    }

    #[\Override]
    public function getName(): string
    {
        return $this->projector->getName();
    }

    #[\Override]
    public function delete(bool $deleteProjection): void
    {
        $this->projector->delete($deleteProjection);
    }

    #[\Override]
    public function readModel(): ReadModel
    {
        return $this->projector->readModel();
    }

    /**
     * Only releases the lock this run took: it's matched on its value, as Prooph may have already released it, or it may
     * have expired & been taken by another process.
     */
    private function releaseOwnLock(): void
    {
        try {
            $lockedUntil = \Closure::bind(
                fn (): ?string => null === $this->lastLockUpdate ? null : $this->createLockUntilString($this->lastLockUpdate),
                $this->projector,
                PdoEventStoreReadModelProjector::class,
            )();

            if (null === $lockedUntil) {
                return;
            }

            $this->connection
                ->prepare("UPDATE `$this->projectionsTable` SET locked_until = NULL WHERE name = ? AND locked_until = ?")
                ->execute([$this->getName(), $lockedUntil]);
        } catch (\Throwable) {
            // eg the connection was lost: the run's own error is the one to throw & the lock will expire
        }
    }
}
