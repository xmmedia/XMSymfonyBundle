<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\Service;

use Prooph\Bundle\EventStore\Projection\ReadModelProjection;
use Prooph\EventStore\Projection\ProjectionManager;
use Prooph\EventStore\Projection\ProjectionStatus;
use Prooph\EventStore\Projection\ReadModel;
use Prooph\EventStore\Projection\ReadModelProjector;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class ProjectionRunner
{
    public const DEFAULT_MAX_ATTEMPTS = 50;
    /** 1/2 second */
    public const DEFAULT_RETRY_DELAY = 500000;
    /**
     * 20 seconds. Prooph's default is 1 second, but it only renews the lock after each pass & each persist (every
     * 1,000 events by default, OPTION_PERSIST_BLOCK_SIZE), so a block that takes longer than this loses its lock &
     * another process can run the projection at the same time: for a slow projection, lower its persist block size.
     * A process that's killed holds the lock until it expires, so it's shorter than the time run() retries for
     * (max attempts × retry delay), so a run started then still runs once it's expired, instead of throwing.
     */
    public const DEFAULT_LOCK_TIMEOUT_MS = 20000;
    /**
     * Requests for the process that's running the projection, or the next app:projection:run when none is. Prooph acts
     * on them before taking the lock, & without running the projection, so they're waited on: run here, a delete
     * could drop the read model while another process is running it, & a stop would return without projecting.
     */
    private const array WAITED_ON_STATUSES = [
        ProjectionStatus::STOPPING,
        ProjectionStatus::RESETTING,
        ProjectionStatus::DELETING,
        ProjectionStatus::DELETING_INCL_EMITTED_EVENTS,
    ];

    private string $projectionName;
    private ProjectionManager $projectionManager;
    private ReadModelProjector $projector;

    public function __construct(
        private readonly ProjectionManager $projectionsManager,
        private readonly ContainerInterface $projectionManagerForProjectionsLocator,
        private readonly ContainerInterface $projectionsLocator,
        private readonly ContainerInterface $projectionReadModelLocator,
        private readonly ?LoggerInterface $logger = null,
        private readonly int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
        // in microseconds
        private readonly int $retryDelay = self::DEFAULT_RETRY_DELAY,
        private readonly int $lockTimeoutMs = self::DEFAULT_LOCK_TIMEOUT_MS,
    ) {
    }

    public function run(
        string $projectionName,
        bool $keepRunning = false,
        array $readModelProjectionOptions = [],
    ): void {
        $this->projectionName = $projectionName;

        // Prooph sleeps (100ms by default) when a pass handles no events, so a projection that's kept running doesn't
        // poll the event store in a tight loop. A run that isn't kept running stops after that pass, so the sleep only
        // delays the caller, & holds the projection's lock, so others wait to run it. A sleep that's passed is kept
        if (!$keepRunning) {
            $readModelProjectionOptions += [ReadModelProjector::OPTION_SLEEP => 0];
        }

        $this->configure($projectionName, $readModelProjectionOptions);

        try {
            $ranSuccessfully = false;
            $attempts = 0;
            do {
                if ($attempts > 0) {
                    usleep($this->retryDelay);
                }

                $state = $this->state();
                ++$attempts;

                // The lock (locked_until) decides who runs it, not the status: Prooph leaves it "running" when its
                // process is killed or a handler throws, & when one kept running is stopped, so "running" doesn't
                // mean a process is. If one is, it holds the lock & taking it fails, so it's retried
                if (!\in_array($state->getValue(), self::WAITED_ON_STATUSES, true)) {
                    try {
                        $this->projector->run($keepRunning);
                        $ranSuccessfully = true;
                    } catch (\Prooph\EventStore\Exception\RuntimeException $e) {
                        // another process holds the lock: retry until it's done
                        if ($attempts >= $this->maxAttempts || 'Another projection process is already running' !== $e->getMessage()) {
                            throw $e;
                        }
                    }
                }

                if ($attempts > 1 && 0 === $attempts % 5 && $this->logger) {
                    $this->logger->warning(
                        \sprintf(
                            'Projection "%s" could not be run. When checked, it\'s state was "%s". Attempted to run %d times.',
                            $projectionName,
                            $state->getValue(),
                            $attempts,
                        ),
                    );
                }
            } while (!$ranSuccessfully && $attempts < $this->maxAttempts);

            if (!$ranSuccessfully) {
                throw new \RuntimeException(\sprintf('Projection "%s" could not be run. It\'s state is "%s". Attempted %d times.', $projectionName, $state->getValue(), $attempts));
            }
        } catch (\Prooph\EventStore\Exception\ProjectionNotFound) {
            // try running
            // the likely case is the projection has not been initialized
            $this->projector->run($keepRunning);
        }
    }

    public function configure(
        string $projectionName,
        array $readModelProjectionOptions = [],
    ): ReadModelProjector {
        $this->projectionName = $projectionName;
        $readModelProjectionOptions += [ReadModelProjector::OPTION_LOCK_TIMEOUT_MS => $this->lockTimeoutMs];

        if (!$this->projectionManagerForProjectionsLocator->has($this->projectionName)) {
            throw new \RuntimeException(\sprintf('ProjectionManager for "%s" not found', $this->projectionName));
        }
        $this->projectionManager = $this->projectionManagerForProjectionsLocator
            ->get($this->projectionName);

        if (!$this->projectionsLocator->has($this->projectionName)) {
            throw new \RuntimeException(\sprintf('Projection "%s" not found', $this->projectionName));
        }
        /** @var ReadModelProjection $projection */
        $projection = $this->projectionsLocator->get($this->projectionName);

        if (!$this->projectionReadModelLocator->has($this->projectionName)) {
            throw new \RuntimeException(\sprintf('ReadModel for "%s" not found', $this->projectionName));
        }
        /** @var ReadModel $readModel */
        $readModel = $this->projectionReadModelLocator->get($this->projectionName);

        $this->projector = $projection->project(
            $this->projectionManager->createReadModelProjection(
                $this->projectionName,
                $readModel,
                $readModelProjectionOptions,
            ),
        );

        return $this->projector;
    }

    public function state(): ProjectionStatus
    {
        return $this->projectionManager->fetchProjectionStatus(
            $this->projectionName,
        );
    }

    /**
     * The projection manager only returns up to the limit given (20 by default),
     * so it's asked for all of them in one query: paging would run a
     * projection twice or skip one if one's added or removed in between.
     *
     * @param int|null $limit null for all
     *
     * @return string[]
     */
    public function getAllProjectionNames(?int $limit = null): array
    {
        return $this->projectionsManager->fetchProjectionNames(null, $limit ?? \PHP_INT_MAX);
    }
}
