<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\EventSourcing;

use Prooph\Common\Messaging\MessageFactory;
use Prooph\EventStore\Exception\StreamExistsAlready;
use Prooph\EventStore\Exception\StreamNotFound;
use Prooph\EventStore\Metadata\FieldType;
use Prooph\EventStore\Metadata\MetadataMatcher;
use Prooph\EventStore\Metadata\Operator;
use Prooph\EventStore\Pdo\Exception as ProophPdoException;
use Prooph\EventStore\Pdo\Exception\ConcurrencyExceptionFactory;
use Prooph\EventStore\Pdo\Exception\ExtensionNotLoaded;
use Prooph\EventStore\Pdo\Exception\RuntimeException;
use Prooph\EventStore\Pdo\HasQueryHint;
use Prooph\EventStore\Pdo\PdoEventStore;
use Prooph\EventStore\Pdo\PdoStreamIterator;
use Prooph\EventStore\Pdo\PersistenceStrategy;
use Prooph\EventStore\Pdo\PersistenceStrategy\MySqlPersistenceStrategy;
use Prooph\EventStore\Pdo\Util\Json;
use Prooph\EventStore\Pdo\WriteLockStrategy;
use Prooph\EventStore\Pdo\WriteLockStrategy\NoLockStrategy;
use Prooph\EventStore\Stream;
use Prooph\EventStore\StreamIterator\EmptyStreamIterator;
use Prooph\EventStore\StreamName;
use Prooph\EventStore\Util\Assertion;

final class MySqlEventStore implements PdoEventStore
{
    private const int MAX_LOCK_NAME_LENGTH = 64;

    private readonly PersistenceStrategy $persistenceStrategy;

    private readonly int $loadBatchSize;

    private bool $duringCreate = false;

    private readonly ?WriteLockStrategy $writeLockStrategy;

    /**
     * @throws ExtensionNotLoaded
     */
    public function __construct(
        private readonly MessageFactory $messageFactory,
        private readonly \PDO $connection,
        PersistenceStrategy $persistenceStrategy,
        int $loadBatchSize = 10000,
        private readonly string $eventStreamsTable = 'event_streams',
        private readonly bool $disableTransactionHandling = false,
        ?WriteLockStrategy $writeLockStrategy = null,
    ) {
        if (!\extension_loaded('pdo_mysql')) {
            throw ExtensionNotLoaded::with('pdo_mysql');
        }

        if (!$persistenceStrategy instanceof MySqlPersistenceStrategy) {
            @trigger_error(\sprintf(
                '"%s" will expect an instance of "%s" from v2.0.0, please migrate your custom "%s" class.',
                self::class,
                MySqlPersistenceStrategy::class,
                $persistenceStrategy::class,
            ), \E_USER_DEPRECATED);
        }

        $writeLockStrategy ??= new NoLockStrategy();

        Assertion::min($loadBatchSize, 1);
        $this->persistenceStrategy = $persistenceStrategy;
        $this->loadBatchSize = $loadBatchSize;
        $this->writeLockStrategy = $writeLockStrategy;
    }

    #[\Override]
    public function fetchStreamMetadata(StreamName $streamName): array
    {
        $sql = <<<EOT
SELECT metadata FROM `$this->eventStreamsTable`
WHERE real_stream_name = :streamName; 
EOT;

        $statement = $this->connection->prepare($sql);
        try {
            $statement->execute(['streamName' => $streamName->toString()]);
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('00000' !== $statement->errorCode()) {
            throw RuntimeException::fromStatementErrorInfo($statement->errorInfo());
        }

        $stream = $statement->fetch(\PDO::FETCH_OBJ);

        if (!$stream) {
            throw StreamNotFound::with($streamName);
        }

        return Json::decode($stream->metadata);
    }

    #[\Override]
    public function updateStreamMetadata(StreamName $streamName, array $newMetadata): void
    {
        $eventStreamsTable = $this->eventStreamsTable;

        $sql = <<<EOT
UPDATE `$eventStreamsTable`
SET metadata = :metadata
WHERE real_stream_name = :streamName; 
EOT;

        $statement = $this->connection->prepare($sql);
        try {
            $statement->execute([
                'streamName' => $streamName->toString(),
                'metadata'   => Json::encode($newMetadata),
            ]);
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('00000' !== $statement->errorCode()) {
            throw RuntimeException::fromStatementErrorInfo($statement->errorInfo());
        }

        if (1 !== $statement->rowCount()) {
            throw StreamNotFound::with($streamName);
        }
    }

    #[\Override]
    public function hasStream(StreamName $streamName): bool
    {
        $sql = <<<EOT
SELECT COUNT(1) FROM `$this->eventStreamsTable`
WHERE real_stream_name = :streamName;
EOT;

        $statement = $this->connection->prepare($sql);

        try {
            $statement->execute(['streamName' => $streamName->toString()]);
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('00000' !== $statement->errorCode()) {
            throw RuntimeException::fromStatementErrorInfo($statement->errorInfo());
        }

        return 1 === (int) $statement->fetchColumn();
    }

    #[\Override]
    public function create(Stream $stream): void
    {
        $streamName = $stream->streamName();

        $tableName = $this->persistenceStrategy->generateTableName($streamName);

        $this->addStreamToStreamsTable($stream);

        try {
            $this->createSchemaFor($tableName);
        } catch (RuntimeException $exception) {
            $this->connection->exec("DROP TABLE IF EXISTS `$tableName`;");
            $this->removeStreamFromStreamsTable($streamName);

            throw $exception;
        }

        if (!$this->disableTransactionHandling) {
            $this->connection->beginTransaction();
            $this->duringCreate = true;
        }

        try {
            $this->appendTo($streamName, $stream->streamEvents());
        } catch (\Throwable $e) {
            if (!$this->disableTransactionHandling) {
                $this->connection->rollBack();
                $this->duringCreate = false;
            }

            throw $e;
        }

        if (!$this->disableTransactionHandling) {
            $this->connection->commit();
            $this->duringCreate = false;
        }
    }

    /**
     * MySQL's lock names are shared by every database on the server, so the name includes the database: otherwise
     * every site (& every subscriber of a multi-tenant one) on a server takes turns writing to streams of the same
     * name, & a lock left held by one blocks the others. Kept readable, as it shows in
     * performance_schema.metadata_locks, eg `event_write:app.user`. MySQL rejects names over 64
     * characters, so a longer one is cut short & ends with a hash of the full name, so two are very unlikely to match.
     */
    public static function writeLockName(?string $database, StreamName $streamName): string
    {
        $name = \sprintf('event_write:%s.%s', $database ?? '', $streamName->toString());

        if (mb_strlen($name) <= self::MAX_LOCK_NAME_LENGTH) {
            return $name;
        }

        $hash = '~'.substr(sha1($name), 0, 8);

        return mb_substr($name, 0, self::MAX_LOCK_NAME_LENGTH - \strlen($hash)).$hash;
    }

    #[\Override]
    public function appendTo(StreamName $streamName, \Iterator $streamEvents): void
    {
        $data = $this->persistenceStrategy->prepareData($streamEvents);

        if ([] === $data) {
            return;
        }

        // The write lock is released as soon as the events are inserted. In a transaction the store didn't start, they
        // aren't committed yet, so a later append could commit a higher `no` first & a projection would skip these.
        if (!$this->duringCreate && $this->connection->inTransaction()) {
            throw new \LogicException(\sprintf(
                'Events can\'t be appended to "%s" in a transaction the event store didn\'t start. They could be '
                .'committed after events appended later, & projections that have already read past them would never '
                .'apply them. Append them outside the transaction.',
                $streamName,
            ));
        }

        $countEntries = iterator_count($streamEvents);
        $columnNames = $this->persistenceStrategy->columnNames();

        $tableName = $this->persistenceStrategy->generateTableName($streamName);

        $lockName = self::writeLockName(
            $this->connection->query('SELECT DATABASE()')->fetchColumn() ?: null,
            $streamName,
        );
        if (!$this->writeLockStrategy->getLock($lockName)) {
            throw ConcurrencyExceptionFactory::failedToAcquireLock();
        }

        $rowPlaces = '('.implode(', ', array_fill(0, \count($columnNames), '?')).')';
        $allPlaces = implode(', ', array_fill(0, $countEntries, $rowPlaces));

        $sql = 'INSERT INTO `'.$tableName.'` ('.implode(', ', $columnNames).') VALUES '.$allPlaces;

        if (!$this->disableTransactionHandling && !$this->connection->inTransaction()) {
            $this->connection->beginTransaction();
        }

        $statement = $this->connection->prepare($sql);
        try {
            $statement->execute($data);
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('42S02' === $statement->errorInfo()[0]) {
            if (!$this->disableTransactionHandling && $this->connection->inTransaction() && !$this->duringCreate) {
                $this->connection->rollBack();
            }

            $this->writeLockStrategy->releaseLock($lockName);

            throw StreamNotFound::with($streamName);
        }

        if ('23000' === $statement->errorCode()) {
            if (!$this->disableTransactionHandling && $this->connection->inTransaction() && !$this->duringCreate) {
                $this->connection->rollBack();
            }

            $this->writeLockStrategy->releaseLock($lockName);

            throw ConcurrencyExceptionFactory::fromStatementErrorInfo($statement->errorInfo());
        }

        if ('00000' !== $statement->errorCode()) {
            if (!$this->disableTransactionHandling && $this->connection->inTransaction() && !$this->duringCreate) {
                $this->connection->rollBack();
            }

            $this->writeLockStrategy->releaseLock($lockName);

            throw new RuntimeException(
                \sprintf(
                    "Error %s. Maybe the event streams table is not setup?\nError-Info: %s",
                    $statement->errorCode(),
                    $statement->errorInfo()[2],
                ),
            );
        }

        if (!$this->disableTransactionHandling && $this->connection->inTransaction() && !$this->duringCreate) {
            $this->connection->commit();
        }

        $this->writeLockStrategy->releaseLock($lockName);
    }

    #[\Override]
    public function load(
        StreamName $streamName,
        int $fromNumber = 1,
        ?int $count = null,
        ?MetadataMatcher $metadataMatcher = null,
    ): \Iterator {
        [$where, $values] = $this->createWhereClause($metadataMatcher);
        $where[] = '`no` >= :fromNumber';

        $whereCondition = 'WHERE '.implode(' AND ', $where);

        if (null === $count) {
            $limit = $this->loadBatchSize;
        } else {
            $limit = min($count, $this->loadBatchSize);
        }

        $tableName = $this->persistenceStrategy->generateTableName($streamName);

        // only add index hint when querying on aggregate_type, aggregate_id and no
        if ($this->persistenceStrategy instanceof HasQueryHint && 3 === \count($where)) {
            $indexName = $this->persistenceStrategy->indexName();
            $queryHint = "USE INDEX($indexName)";
        } else {
            $queryHint = '';
        }

        $selectQuery = <<<EOT
SELECT * FROM `$tableName` $queryHint
$whereCondition
ORDER BY `no` ASC
LIMIT :limit;
EOT;

        $countQuery = <<<EOT
SELECT COUNT(*) FROM `$tableName` $queryHint
$whereCondition
EOT;

        $selectStatement = $this->connection->prepare($selectQuery);
        $selectStatement->setFetchMode(\PDO::FETCH_OBJ);

        $selectStatement->bindValue(':fromNumber', $fromNumber, \PDO::PARAM_INT);
        $selectStatement->bindValue(':limit', $limit, \PDO::PARAM_INT);

        $countStatement = $this->connection->prepare($countQuery);
        $countStatement->setFetchMode(\PDO::FETCH_OBJ);

        $countStatement->bindValue(':fromNumber', $fromNumber, \PDO::PARAM_INT);

        foreach ($values as $parameter => $value) {
            $selectStatement->bindValue($parameter, $value, \is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
            $countStatement->bindValue($parameter, $value, \is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }

        try {
            $selectStatement->execute();
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('42S22' === $selectStatement->errorCode()) {
            throw new \UnexpectedValueException('Unknown field given in metadata matcher');
        }

        $this->assertLoaded($selectStatement, $streamName);

        return new PdoStreamIterator(
            $selectStatement,
            $countStatement,
            $this->messageFactory,
            $this->loadBatchSize,
            $fromNumber,
            $count,
            true,
        );
    }

    #[\Override]
    public function loadReverse(
        StreamName $streamName,
        ?int $fromNumber = null,
        ?int $count = null,
        ?MetadataMatcher $metadataMatcher = null,
    ): \Iterator {
        $fromNumber ??= \PHP_INT_MAX;
        [$where, $values] = $this->createWhereClause($metadataMatcher);
        $where[] = '`no` <= :fromNumber';

        $whereCondition = 'WHERE '.implode(' AND ', $where);

        if (null === $count) {
            $limit = $this->loadBatchSize;
        } else {
            $limit = min($count, $this->loadBatchSize);
        }

        $tableName = $this->persistenceStrategy->generateTableName($streamName);

        // only add index hint when querying on aggregate_type, aggregate_id and no
        if ($this->persistenceStrategy instanceof HasQueryHint && 3 === \count($where)) {
            $indexName = $this->persistenceStrategy->indexName();
            $queryHint = "USE INDEX($indexName)";
        } else {
            $queryHint = '';
        }

        $selectQuery = <<<EOT
SELECT * FROM `$tableName` $queryHint
$whereCondition
ORDER BY `no` DESC
LIMIT :limit;
EOT;

        $countQuery = <<<EOT
SELECT COUNT(*) FROM `$tableName` $queryHint
$whereCondition
EOT;

        $selectStatement = $this->connection->prepare($selectQuery);
        $selectStatement->setFetchMode(\PDO::FETCH_OBJ);

        $selectStatement->bindValue(':fromNumber', $fromNumber, \PDO::PARAM_INT);
        $selectStatement->bindValue(':limit', $limit, \PDO::PARAM_INT);

        $countStatement = $this->connection->prepare($countQuery);
        $countStatement->setFetchMode(\PDO::FETCH_OBJ);

        $countStatement->bindValue(':fromNumber', $fromNumber, \PDO::PARAM_INT);

        foreach ($values as $parameter => $value) {
            $selectStatement->bindValue($parameter, $value, \is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
            $countStatement->bindValue($parameter, $value, \is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }

        try {
            $selectStatement->execute();
            $countStatement->execute();
        } catch (\PDOException) {
            // ignore and check error code
        }

        $this->assertLoaded($selectStatement, $streamName);
        $this->assertLoaded($countStatement, $streamName);

        $counted = (int) $countStatement->fetchColumn();

        if (0 === (null === $count ? $counted : min($counted, $count))) {
            return new EmptyStreamIterator();
        }

        return new PdoStreamIterator(
            $selectStatement,
            $countStatement,
            $this->messageFactory,
            $this->loadBatchSize,
            $fromNumber,
            $count,
            false,
        );
    }

    /**
     * Only a missing table means the stream doesn't exist. Any other error (eg MySQL running out of sort memory, or a
     * lost connection) is thrown as it is, as the repositories take StreamNotFound to mean there's no aggregate.
     */
    private function assertLoaded(\PDOStatement $statement, StreamName $streamName): void
    {
        if ('00000' === $statement->errorCode()) {
            return;
        }

        if ('42S02' === $statement->errorCode()) {
            throw StreamNotFound::with($streamName);
        }

        throw RuntimeException::fromStatementErrorInfo($statement->errorInfo());
    }

    #[\Override]
    public function delete(StreamName $streamName): void
    {
        if (!$this->disableTransactionHandling && !$this->connection->inTransaction()) {
            $this->connection->beginTransaction();
        }

        try {
            $this->removeStreamFromStreamsTable($streamName);
        } catch (StreamNotFound $exception) {
            if (!$this->disableTransactionHandling && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            throw $exception;
        }

        $encodedStreamName = $this->persistenceStrategy->generateTableName($streamName);

        $deleteEventStreamSql = <<<EOT
DROP TABLE IF EXISTS `$encodedStreamName`;
EOT;

        $statement = $this->connection->prepare($deleteEventStreamSql);
        try {
            $statement->execute();
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('00000' !== $statement->errorCode()) {
            throw RuntimeException::fromStatementErrorInfo($statement->errorInfo());
        }

        if (!$this->disableTransactionHandling && $this->connection->inTransaction()) {
            $this->connection->commit();
        }
    }

    #[\Override]
    public function fetchStreamNames(
        ?string $filter,
        ?MetadataMatcher $metadataMatcher,
        int $limit = 20,
        int $offset = 0,
    ): array {
        [$where, $values] = $this->createWhereClause($metadataMatcher);

        if (null !== $filter) {
            $where[] = '`real_stream_name` = :filter';
            $values[':filter'] = $filter;
        }

        $whereCondition = implode(' AND ', $where);

        if (!empty($whereCondition)) {
            $whereCondition = 'WHERE '.$whereCondition;
        }

        $query = <<<SQL
SELECT `real_stream_name` FROM `$this->eventStreamsTable`
$whereCondition
ORDER BY `real_stream_name` ASC
LIMIT $offset, $limit
SQL;

        $statement = $this->connection->prepare($query);
        $statement->setFetchMode(\PDO::FETCH_OBJ);
        try {
            $statement->execute($values);
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('00000' !== $statement->errorCode()) {
            $errorCode = $statement->errorCode();
            $errorInfo = $statement->errorInfo()[2];

            throw new RuntimeException(
                "Error $errorCode. Maybe the event streams table is not setup?\nError-Info: $errorInfo",
            );
        }

        $result = $statement->fetchAll();

        $streamNames = [];

        foreach ($result as $streamName) {
            $streamNames[] = new StreamName($streamName->real_stream_name);
        }

        return $streamNames;
    }

    #[\Override]
    public function fetchStreamNamesRegex(
        string $filter,
        ?MetadataMatcher $metadataMatcher,
        int $limit = 20,
        int $offset = 0,
    ): array {
        if (empty($filter) || false === @preg_match("/$filter/", '')) {
            throw new ProophPdoException\InvalidArgumentException('Invalid regex pattern given');
        }
        [$where, $values] = $this->createWhereClause($metadataMatcher);

        $where[] = '`real_stream_name` REGEXP :filter';
        $values[':filter'] = $filter;

        $whereCondition = 'WHERE '.implode(' AND ', $where);

        $query = <<<SQL
SELECT `real_stream_name` FROM `$this->eventStreamsTable`
$whereCondition
ORDER BY `real_stream_name` ASC
LIMIT $offset, $limit
SQL;

        $statement = $this->connection->prepare($query);
        $statement->setFetchMode(\PDO::FETCH_OBJ);
        try {
            $statement->execute($values);
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('00000' !== $statement->errorCode()) {
            $errorCode = $statement->errorCode();
            $errorInfo = $statement->errorInfo()[2];

            throw new RuntimeException(
                "Error $errorCode. Maybe the event streams table is not setup?\nError-Info: $errorInfo",
            );
        }

        $result = $statement->fetchAll();

        $streamNames = [];

        foreach ($result as $streamName) {
            $streamNames[] = new StreamName($streamName->real_stream_name);
        }

        return $streamNames;
    }

    #[\Override]
    public function fetchCategoryNames(?string $filter, int $limit = 20, int $offset = 0): array
    {
        $values = [];

        if (null !== $filter) {
            $whereCondition = 'WHERE `category` = :filter AND `category` IS NOT NULL';
            $values[':filter'] = $filter;
        } else {
            $whereCondition = 'WHERE `category` IS NOT NULL';
        }

        $query = <<<SQL
SELECT `category` FROM `$this->eventStreamsTable`
$whereCondition
GROUP BY `category`
ORDER BY `category` ASC
LIMIT $offset, $limit
SQL;

        $statement = $this->connection->prepare($query);
        $statement->setFetchMode(\PDO::FETCH_OBJ);
        try {
            $statement->execute($values);
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('00000' !== $statement->errorCode()) {
            $errorCode = $statement->errorCode();
            $errorInfo = $statement->errorInfo()[2];

            throw new RuntimeException(
                "Error $errorCode. Maybe the event streams table is not setup?\nError-Info: $errorInfo",
            );
        }

        $result = $statement->fetchAll();

        $categoryNames = [];

        foreach ($result as $categoryName) {
            $categoryNames[] = $categoryName->category;
        }

        return $categoryNames;
    }

    #[\Override]
    public function fetchCategoryNamesRegex(string $filter, int $limit = 20, int $offset = 0): array
    {
        if (empty($filter) || false === @preg_match("/$filter/", '')) {
            throw new ProophPdoException\InvalidArgumentException('Invalid regex pattern given');
        }

        $values[':filter'] = $filter;

        $whereCondition = 'WHERE `category` REGEXP :filter AND `category` IS NOT NULL';

        $query = <<<SQL
SELECT `category` FROM `$this->eventStreamsTable`
$whereCondition
GROUP BY `category`
ORDER BY `category` ASC
LIMIT $offset, $limit
SQL;

        $statement = $this->connection->prepare($query);
        $statement->setFetchMode(\PDO::FETCH_OBJ);
        try {
            $statement->execute($values);
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('00000' !== $statement->errorCode()) {
            $errorCode = $statement->errorCode();
            $errorInfo = $statement->errorInfo()[2];

            throw new RuntimeException(
                "Error $errorCode. Maybe the event streams table is not setup?\nError-Info: $errorInfo",
            );
        }

        $result = $statement->fetchAll();

        $categoryNames = [];

        foreach ($result as $categoryName) {
            $categoryNames[] = $categoryName->category;
        }

        return $categoryNames;
    }

    private function createWhereClause(?MetadataMatcher $metadataMatcher): array
    {
        $where = [];
        $values = [];

        if (null === $metadataMatcher) {
            return [
                $where,
                $values,
            ];
        }

        foreach ($metadataMatcher->data() as $key => $match) {
            /** @var FieldType $fieldType */
            $fieldType = $match['fieldType'];
            $field = $match['field'];
            /** @var Operator $operator */
            $operator = $match['operator'];
            $value = $match['value'];
            $parameters = [];

            if (\is_array($value)) {
                foreach ($value as $k => $v) {
                    $parameters[] = ':metadata_'.$key.'_'.$k;
                }
            } else {
                $parameters = [':metadata_'.$key];
            }

            $parameterString = implode(', ', $parameters);

            $operatorStringEnd = '';

            if ($operator->is(Operator::REGEX())) {
                $operatorString = 'REGEXP';
            } elseif ($operator->is(Operator::IN())) {
                $operatorString = 'IN (';
                $operatorStringEnd = ')';
            } elseif ($operator->is(Operator::NOT_IN())) {
                $operatorString = 'NOT IN (';
                $operatorStringEnd = ')';
            } else {
                $operatorString = $operator->getValue();
            }

            if ($fieldType->is(FieldType::METADATA())) {
                if (\is_bool($value)) {
                    $where[] = "metadata->'$.$field' $operatorString ".var_export($value, true).' '.$operatorStringEnd;
                    continue;
                }

                $where[] = "JSON_UNQUOTE(metadata->'$.$field') $operatorString $parameterString $operatorStringEnd";
            } else {
                if (\is_bool($value)) {
                    $where[] = "`$field` $operatorString ".var_export($value, true).' '.$operatorStringEnd;
                    continue;
                }

                $where[] = "`$field` $operatorString $parameterString $operatorStringEnd";
            }

            $value = (array) $value;
            foreach ($value as $k => $v) {
                $values[$parameters[$k]] = $v;
            }
        }

        return [
            $where,
            $values,
        ];
    }

    private function addStreamToStreamsTable(Stream $stream): void
    {
        $realStreamName = $stream->streamName()->toString();

        $pos = strpos($realStreamName, '-');

        if (false !== $pos && $pos > 0) {
            $category = substr($realStreamName, 0, $pos);
        } else {
            $category = null;
        }

        $streamName = $this->persistenceStrategy->generateTableName($stream->streamName());
        $metadata = Json::encode($stream->metadata());

        $sql = <<<EOT
INSERT INTO `$this->eventStreamsTable` (real_stream_name, stream_name, metadata, category)
VALUES (:realStreamName, :streamName, :metadata, :category);
EOT;

        $statement = $this->connection->prepare($sql);
        try {
            $result = $statement->execute([
                ':realStreamName' => $realStreamName,
                ':streamName'     => $streamName,
                ':metadata'       => $metadata,
                ':category'       => $category,
            ]);
        } catch (\PDOException) {
            $result = false;
        }

        if (!$result) {
            if ('23000' === $statement->errorCode()) {
                throw StreamExistsAlready::with($stream->streamName());
            }

            $errorCode = $statement->errorCode();
            $errorInfo = $statement->errorInfo()[2];

            throw new RuntimeException(
                "Error $errorCode. Maybe the event streams table is not setup?\nError-Info: $errorInfo",
            );
        }
    }

    private function removeStreamFromStreamsTable(StreamName $streamName): void
    {
        $deleteEventStreamTableEntrySql = <<<EOT
DELETE FROM `$this->eventStreamsTable` WHERE real_stream_name = ?;
EOT;

        $statement = $this->connection->prepare($deleteEventStreamTableEntrySql);
        try {
            $statement->execute([$streamName->toString()]);
        } catch (\PDOException) {
            // ignore and check error code
        }

        if ('00000' !== $statement->errorCode()) {
            throw RuntimeException::fromStatementErrorInfo($statement->errorInfo());
        }

        if (1 !== $statement->rowCount()) {
            throw StreamNotFound::with($streamName);
        }
    }

    private function createSchemaFor(string $tableName): void
    {
        $schema = $this->persistenceStrategy->createSchema($tableName);

        foreach ($schema as $command) {
            $statement = $this->connection->prepare($command);
            try {
                $result = $statement->execute();
            } catch (\PDOException) {
                $result = false;
            }

            if (!$result) {
                throw new RuntimeException('Error during createSchemaFor: '.implode('; ', $statement->errorInfo()));
            }
        }
    }
}
