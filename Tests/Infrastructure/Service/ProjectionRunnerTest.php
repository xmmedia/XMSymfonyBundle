<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\Infrastructure\Service;

use Prooph\Bundle\EventStore\Projection\ReadModelProjection;
use Prooph\EventStore\Exception\ProjectionNotFound;
use Prooph\EventStore\Exception\RuntimeException;
use Prooph\EventStore\Projection\ProjectionManager;
use Prooph\EventStore\Projection\ProjectionStatus;
use Prooph\EventStore\Projection\ReadModel;
use Prooph\EventStore\Projection\ReadModelProjector;
use Psr\Container\ContainerInterface;
use Xm\SymfonyBundle\Infrastructure\Service\ProjectionRunner;
use Xm\SymfonyBundle\Test\BaseTestCase;

class ProjectionRunnerTest extends BaseTestCase
{
    private const string PROJECTION = 'fake_projection';

    public function testRun(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false);

        $this->runner($projector, [ProjectionStatus::IDLE()])
            ->run(self::PROJECTION);
    }

    /**
     * A run that isn't kept running stops once it's caught up, so it doesn't sleep after its last pass.
     */
    public function testRunDoesntSleep(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false);

        $this->runner($projector, [ProjectionStatus::IDLE()], expectedOptions: [ReadModelProjector::OPTION_SLEEP => 0])
            ->run(self::PROJECTION);
    }

    public function testRunKeepsTheOptionsPassed(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false);

        $options = [
            ReadModelProjector::OPTION_SLEEP              => 5000,
            ReadModelProjector::OPTION_PERSIST_BLOCK_SIZE => 10,
        ];

        $this->runner($projector, [ProjectionStatus::IDLE()], expectedOptions: $options)
            ->run(self::PROJECTION, false, $options);
    }

    public function testRunAddsNoSleepToTheOtherOptions(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false);

        $this->runner(
            $projector,
            [ProjectionStatus::IDLE()],
            expectedOptions: [
                ReadModelProjector::OPTION_PERSIST_BLOCK_SIZE => 10,
                ReadModelProjector::OPTION_SLEEP              => 0,
            ],
        )->run(self::PROJECTION, false, [ReadModelProjector::OPTION_PERSIST_BLOCK_SIZE => 10]);
    }

    /**
     * A projection that's kept running sleeps between passes (Prooph's default), so it doesn't poll in a tight loop.
     */
    public function testRunKeptRunningSleeps(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(true);

        $this->runner($projector, [ProjectionStatus::IDLE()], expectedOptions: [])
            ->run(self::PROJECTION, true);
    }

    public function testRunKeepsTheLockTimeoutPassed(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false);

        $options = [ReadModelProjector::OPTION_LOCK_TIMEOUT_MS => 5000];

        $this->runner($projector, [ProjectionStatus::IDLE()], expectedOptions: $options + [ReadModelProjector::OPTION_SLEEP => 0])
            ->run(self::PROJECTION, false, $options);
    }

    public function testConfigureSetsTheLockTimeout(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);

        $runner = $this->runner(
            $projector,
            [],
            expectedOptions: [ReadModelProjector::OPTION_LOCK_TIMEOUT_MS => 2000],
            lockTimeoutMs: 2000,
        );

        $this->assertSame($projector, $runner->configure(self::PROJECTION));
    }

    /**
     * A killed process holds the lock until it expires, so a run started then must keep retrying until it has.
     */
    public function testRetriesOutlastTheLockTimeout(): void
    {
        $retryFor = (ProjectionRunner::DEFAULT_MAX_ATTEMPTS - 1) * ProjectionRunner::DEFAULT_RETRY_DELAY;

        $this->assertGreaterThan(ProjectionRunner::DEFAULT_LOCK_TIMEOUT_MS * 1000, $retryFor);
    }

    /**
     * The projection status is read from the status column, but the lock is
     * acquired on the locked_until column, so another process can acquire the
     * lock after the status has been read as idle. The run must be retried,
     * not silently skipped, otherwise the read model is left stale.
     */
    public function testRunRetriesWhenLockAcquiredByAnotherProcessAfterStatusRead(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false)
            ->andThrow(new RuntimeException('Another projection process is already running'))
            ->ordered();
        $projector->shouldReceive('run')
            ->once()
            ->with(false)
            ->ordered();

        $this->runner($projector, [ProjectionStatus::IDLE(), ProjectionStatus::IDLE()])
            ->run(self::PROJECTION);
    }

    /**
     * Prooph leaves the status "running" when its process is killed or a handler throws, so the lock decides.
     */
    public function testRunWhenLeftRunning(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false);

        $this->runner($projector, [ProjectionStatus::RUNNING()])
            ->run(self::PROJECTION);
    }

    public function testRunRetriesWhenRunningByAnotherProcess(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false)
            ->andThrow(new RuntimeException('Another projection process is already running'))
            ->ordered();
        $projector->shouldReceive('run')
            ->once()
            ->with(false)
            ->ordered();

        $this->runner($projector, [ProjectionStatus::RUNNING(), ProjectionStatus::IDLE()])
            ->run(self::PROJECTION);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('waitedOnStatusProvider')]
    public function testRunWaitsOnStatus(ProjectionStatus $status): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false);

        $this->runner($projector, [$status, ProjectionStatus::IDLE()])
            ->run(self::PROJECTION);
    }

    /**
     * The process that's running the projection acts on these, & Prooph acts on them before taking the lock.
     */
    public static function waitedOnStatusProvider(): \Generator
    {
        yield 'stopping' => [ProjectionStatus::STOPPING()];
        yield 'resetting' => [ProjectionStatus::RESETTING()];
        yield 'deleting' => [ProjectionStatus::DELETING()];
        yield 'deleting incl emitted events' => [ProjectionStatus::DELETING_INCL_EMITTED_EVENTS()];
    }

    public function testRunThrowsWhenLockNeverAcquired(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->times(3)
            ->with(false)
            ->andThrow(new RuntimeException('Another projection process is already running'));

        $runner = $this->runner(
            $projector,
            array_fill(0, 3, ProjectionStatus::IDLE()),
            3,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Another projection process is already running');

        $runner->run(self::PROJECTION);
    }

    public function testRunThrowsWhenStatusNeverChanges(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldNotReceive('run');

        $runner = $this->runner(
            $projector,
            array_fill(0, 3, ProjectionStatus::STOPPING()),
            3,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains(
            'Projection "fake_projection" could not be run. It\'s state is "stopping". Attempted 3 times.',
        );

        $runner->run(self::PROJECTION);
    }

    public function testRunRethrowsOtherRuntimeExceptions(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false)
            ->andThrow(new RuntimeException('Something else went wrong'));

        $runner = $this->runner($projector, [ProjectionStatus::IDLE()]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Something else went wrong');

        $runner->run(self::PROJECTION);
    }

    public function testRunWhenProjectionNotInitialized(): void
    {
        $projector = \Mockery::mock(ReadModelProjector::class);
        $projector->shouldReceive('run')
            ->once()
            ->with(false);

        $this->runner($projector, [ProjectionNotFound::withName(self::PROJECTION)])
            ->run(self::PROJECTION);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('allProjectionNamesProvider')]
    public function testGetAllProjectionNames(int $count, ?int $limit, int $expectedCount): void
    {
        $names = array_map(static fn (int $i): string => \sprintf('projection_%03d', $i), 0 === $count ? [] : range(1, $count));

        $result = $this->namesRunner($names, $limit ?? \PHP_INT_MAX)->getAllProjectionNames($limit);

        $this->assertSame(\array_slice($names, 0, $expectedCount), $result);
    }

    public static function allProjectionNamesProvider(): \Generator
    {
        yield 'none'                 => [0, null, 0];
        yield 'fewer than 20'        => [5, null, 5];
        yield 'more than 20'         => [45, null, 45];
        yield 'limit'                => [45, 10, 10];
        yield 'limit over the count' => [5, 10, 5];
    }

    public function testGetAllProjectionNamesWithInMemoryManager(): void
    {
        $eventStore = new \Prooph\EventStore\InMemoryEventStore();
        $manager = new \Prooph\EventStore\Projection\InMemoryProjectionManager($eventStore);

        $names = [];
        foreach (range(1, 25) as $i) {
            $names[] = $name = \sprintf('projection_%03d', $i);
            $manager->createReadModelProjection($name, \Mockery::mock(ReadModel::class));
        }

        $runner = new ProjectionRunner(
            $manager,
            \Mockery::mock(ContainerInterface::class),
            \Mockery::mock(ContainerInterface::class),
            \Mockery::mock(ContainerInterface::class),
        );

        $this->assertSame($names, $runner->getAllProjectionNames());
    }

    /**
     * @param string[] $names
     */
    private function namesRunner(array $names, int $expectedLimit): ProjectionRunner
    {
        $projectionManager = \Mockery::mock(ProjectionManager::class);
        $projectionManager->shouldReceive('fetchProjectionNames')
            ->once()
            ->with(null, $expectedLimit)
            ->andReturnUsing(static fn (?string $filter, int $limit): array => \array_slice($names, 0, $limit));

        return new ProjectionRunner(
            $projectionManager,
            \Mockery::mock(ContainerInterface::class),
            \Mockery::mock(ContainerInterface::class),
            \Mockery::mock(ContainerInterface::class),
        );
    }

    /**
     * @param array<ProjectionStatus|\Throwable> $statuses        returned, in order, by fetchProjectionStatus()
     * @param array<string, mixed>|null          $expectedOptions the projection's options, when they're checked,
     *                                                            with the lock timeout added when it's not given
     */
    private function runner(
        ReadModelProjector $projector,
        array $statuses,
        int $maxAttempts = ProjectionRunner::DEFAULT_MAX_ATTEMPTS,
        ?array $expectedOptions = null,
        int $lockTimeoutMs = ProjectionRunner::DEFAULT_LOCK_TIMEOUT_MS,
    ): ProjectionRunner {
        $projectionManager = \Mockery::mock(ProjectionManager::class);
        $expectation = $projectionManager->shouldReceive('createReadModelProjection')
            ->once()
            ->andReturn($projector);
        if (null !== $expectedOptions) {
            $expectedOptions += [ReadModelProjector::OPTION_LOCK_TIMEOUT_MS => $lockTimeoutMs];
            $expectation->with(self::PROJECTION, \Mockery::type(ReadModel::class), $expectedOptions);
        }

        foreach ($statuses as $status) {
            $expectation = $projectionManager->shouldReceive('fetchProjectionStatus')
                ->once()
                ->with(self::PROJECTION)
                ->ordered();

            if ($status instanceof \Throwable) {
                $expectation->andThrow($status);
            } else {
                $expectation->andReturn($status);
            }
        }

        $projection = \Mockery::mock(ReadModelProjection::class);
        $projection->shouldReceive('project')
            ->once()
            ->with($projector)
            ->andReturn($projector);

        return new ProjectionRunner(
            \Mockery::mock(ProjectionManager::class),
            $this->locator($projectionManager),
            $this->locator($projection),
            $this->locator(\Mockery::mock(ReadModel::class)),
            maxAttempts: $maxAttempts,
            // don't slow the tests down with the delay between attempts
            retryDelay: 0,
            lockTimeoutMs: $lockTimeoutMs,
        );
    }

    private function locator(object $service): ContainerInterface
    {
        $locator = \Mockery::mock(ContainerInterface::class);
        $locator->shouldReceive('has')
            ->with(self::PROJECTION)
            ->andReturn(true);
        $locator->shouldReceive('get')
            ->with(self::PROJECTION)
            ->andReturn($service);

        return $locator;
    }
}
