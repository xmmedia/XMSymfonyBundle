<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\EventSourcing;

use Prooph\Common\Messaging\FQCNMessageFactory;
use Prooph\EventStore\Pdo\PersistenceStrategy\MySqlSingleStreamStrategy;
use Prooph\EventStore\Projection\ReadModel;
use Prooph\EventStore\Projection\ReadModelProjector;
use Prooph\EventStore\StreamName;
use Xm\SymfonyBundle\EventSourcing\MySqlEventStore;
use Xm\SymfonyBundle\EventSourcing\MySqlProjectionManager;
use Xm\SymfonyBundle\Test\BaseTestCase;

/**
 * Runs Prooph's projector on SQLite, where loading from an event stream that doesn't exist is an error, not StreamNotFound.
 */
class MySqlReadModelProjectorTest extends BaseTestCase
{
    private const string PROJECTION = 'fake_projection';

    private \PDO $connection;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new \PDO('sqlite::memory:');
        $this->connection->exec('CREATE TABLE projections (
            no INTEGER PRIMARY KEY, name TEXT, position TEXT, state TEXT, status TEXT, locked_until TEXT
        )');
    }

    public function testLoadErrorIsThrownAndReleasesTheLock(): void
    {
        $this->addProjection();

        $e = $this->runAndCatch($this->projector($this->readModel()));

        $this->assertStringContainsString('no such table', $e->getMessage());
        $this->assertNull($this->projection()['locked_until']);
    }

    public function testErrorInitializingTheReadModelReleasesTheLock(): void
    {
        $this->addProjection();
        $readModel = $this->readModel(false);
        $readModel->shouldReceive('init')->once()->andThrow(new \RuntimeException('init failed'));

        $this->assertSame('init failed', $this->runAndCatch($this->projector($readModel))->getMessage());
        $this->assertNull($this->projection()['locked_until']);
    }

    public function testLockHeldByAnotherProcessIsKept(): void
    {
        $lockedUntil = '2999-01-01T00:00:00.000000';
        $this->addProjection($lockedUntil);

        $this->assertSame(
            // ProjectionRunner retries on this message
            'Another projection process is already running',
            $this->runAndCatch($this->projector($this->readModel()))->getMessage(),
        );
        $this->assertSame($lockedUntil, $this->projection()['locked_until']);
    }

    /**
     * A slow run can lose its lock when it expires.
     */
    public function testLockTakenOverByAnotherProcessIsKept(): void
    {
        $lockedUntil = '2999-01-01T00:00:00.000000';
        $this->addProjection();
        $readModel = $this->readModel(false);
        $readModel->shouldReceive('init')->once()->andReturnUsing(function () use ($lockedUntil): never {
            $this->connection->exec("UPDATE projections SET locked_until = '$lockedUntil'");

            throw new \RuntimeException('init failed');
        });

        $this->assertSame('init failed', $this->runAndCatch($this->projector($readModel))->getMessage());
        $this->assertSame($lockedUntil, $this->projection()['locked_until']);
    }

    /**
     * In debug, Symfony throws the undefined variable's warning, before the TypeError.
     */
    public function testLoadErrorIsThrownWhenWarningsAre(): void
    {
        $this->addProjection();
        $projector = $this->projector($this->readModel());

        set_error_handler(static fn (int $type, string $message): never => throw new \ErrorException($message, 0, $type));
        try {
            $projector->run(false);
            $this->fail('Nothing was thrown.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('no such table', $e->getMessage());
        } finally {
            restore_error_handler();
        }

        $this->assertNull($this->projection()['locked_until']);
    }

    /**
     * Prooph releases the lock itself after the first events are loaded, including when it's kept running.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('keepRunningProvider')]
    public function testErrorAfterTheFirstEventsAreLoaded(bool $keepRunning): void
    {
        $this->addProjection();
        $this->addEventStream();
        $this->connection->exec("INSERT INTO `{$this->eventStreamTable()}` (no) VALUES (1)");
        $readModel = $this->readModel();
        $readModel->shouldNotReceive('persist');

        $this->runAndCatch($this->projector($readModel), $keepRunning);

        $this->assertNull($this->projection()['locked_until']);
        $this->assertSame('{}', $this->projection()['position']);
    }

    public static function keepRunningProvider(): \Generator
    {
        yield 'run once' => [false];
        yield 'kept running' => [true];
    }

    public function testRun(): void
    {
        $this->addProjection();
        $this->addEventStream();

        $this->projector($this->readModel())->run(false);

        $this->assertNull($this->projection()['locked_until']);
        $this->assertSame('idle', $this->projection()['status']);
    }

    public function testFluentMethodsKeepTheProjector(): void
    {
        $projector = $this->projectionManager()->createReadModelProjection(self::PROJECTION, $this->readModel());

        $this->assertSame($projector, $projector->fromStream('fake'));
        $this->assertSame($projector, $projector->when([]));
        $this->assertSame(self::PROJECTION, $projector->getName());
    }

    private function readModel(bool $initialized = true): ReadModel&\Mockery\MockInterface
    {
        $readModel = \Mockery::mock(ReadModel::class);
        $readModel->shouldReceive('isInitialized')->andReturn($initialized);

        return $readModel;
    }

    private function projector(ReadModel $readModel): ReadModelProjector
    {
        return $this->projectionManager()
            ->createReadModelProjection(self::PROJECTION, $readModel, [
                ReadModelProjector::OPTION_LOCK_TIMEOUT_MS => 20000,
                ReadModelProjector::OPTION_SLEEP           => 0,
            ])
            ->fromStream('fake')
            ->whenAny(function (): void {
                $this->fail('There are no events.');
            });
    }

    private function projectionManager(): MySqlProjectionManager
    {
        return new MySqlProjectionManager(
            new MySqlEventStore(new FQCNMessageFactory(), $this->connection, new MySqlSingleStreamStrategy()),
            $this->connection,
        );
    }

    private function runAndCatch(ReadModelProjector $projector, bool $keepRunning = false): \Throwable
    {
        try {
            // Prooph's undefined variable is also a warning
            @$projector->run($keepRunning);
        } catch (\Throwable $e) {
            return $e;
        }

        $this->fail('Nothing was thrown.');
    }

    private function addProjection(?string $lockedUntil = null): void
    {
        $this->connection
            ->prepare('INSERT INTO projections (name, position, state, status, locked_until) VALUES (?, ?, ?, ?, ?)')
            ->execute([self::PROJECTION, '{}', '{}', 'idle', $lockedUntil]);
    }

    /**
     * @return array<string, mixed>
     */
    private function projection(): array
    {
        return $this->connection->query('SELECT * FROM projections')->fetch(\PDO::FETCH_ASSOC);
    }

    private function addEventStream(): void
    {
        $this->connection->exec("CREATE TABLE `{$this->eventStreamTable()}` (
            no INTEGER PRIMARY KEY, event_id TEXT, event_name TEXT, payload TEXT, metadata TEXT, created_at TEXT
        )");
    }

    private function eventStreamTable(): string
    {
        return new MySqlSingleStreamStrategy()->generateTableName(new StreamName('fake'));
    }
}
