<?php

declare(strict_types=1);

namespace ON\Database;

use ON\Database\Pdo\PdoConnection;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteCommand;
use ON\Database\Query\Write\WriteResult;
use ON\Database\Schema\Builder\SchemaBuilder;
use ON\Database\Sql\Dialect\DialectFactory;
use ON\Database\Sql\Dialect\DialectInterface;
use ON\Database\Sql\SqlWriteExecutor;
use PDO;

/**
 * Primary facade for database queries, writes, schema operations, and parameterized SQL.
 */
final class Database
{
	private readonly DialectInterface $dialect;

	private readonly SqlWriteExecutor $writeExecutor;

	private ?SchemaBuilder $schema = null;

	public function __construct(
		private readonly ConnectionInterface $connection,
		?DialectInterface $dialect = null,
	) {
		$this->dialect = $dialect ?? DialectFactory::forConnection($connection);
		$this->writeExecutor = new SqlWriteExecutor($connection, $this->dialect);
	}

	public static function fromPdo(PDO $pdo, string $tablePrefix = '', ?bool $insertReturning = null): self
	{
		return new self(new PdoConnection($pdo, $tablePrefix, $insertReturning));
	}

	public static function connect(ConnectionConfig $config): self
	{
		return new self(PdoConnection::connect($config));
	}

	public static function sqliteMemory(string $tablePrefix = '', bool $enableForeignKeys = true): self
	{
		return new self(PdoConnection::sqliteMemory($tablePrefix, $enableForeignKeys));
	}

	public function connection(): ConnectionInterface
	{
		return $this->connection;
	}

	public function dialect(): DialectInterface
	{
		return $this->dialect;
	}

	public function family(): DatabaseFamily
	{
		return $this->connection->family();
	}

	public function tablePrefix(): string
	{
		return $this->connection->tablePrefix();
	}

	public function table(string $name, ?string $alias = null): Table
	{
		return new Table($this->connection, $this->dialect, $this->writeExecutor, $name, $alias);
	}

	public function schema(): SchemaBuilder
	{
		return $this->schema ??= new SchemaBuilder($this->connection, $this->dialect);
	}

	public function writeExecutor(): SqlWriteExecutor
	{
		return $this->writeExecutor;
	}

	public function execute(WriteCommand $command): WriteResult
	{
		return $command->executeOn($this);
	}

	/**
	 * Inserts one row and returns the requested physical columns.
	 *
	 * @param list<list<string>> $uniqueKeys Declared, stable physical keys, primary key first.
	 * @param bool $autoIncrement Whether lastInsertId() identifies a missing primary key.
	 * @param ?string $sequence Named sequence for lastInsertId() when using the fallback.
	 */
	public function executeInsert(
		PersistenceCommand $command,
		array $uniqueKeys,
		bool $autoIncrement = false,
		?string $sequence = null,
	): WriteResult {
		return $this->writeExecutor->executeInsert($command, $uniqueKeys, $autoIncrement, $sequence);
	}

	/**
	 * Insert one row or match an existing row under database equality. Both paths
	 * return only the requested projection. A match has zero affected rows and one matched row.
	 *
	 * @param list<list<string>> $uniqueKeys All stable physical unique keys, primary first.
	 * @param list<string> $match Required non-null columns including a complete unique key.
	 */
	public function executeInsertOrMatch(
		PersistenceCommand $command,
		array $uniqueKeys,
		array $match,
		bool $autoIncrement = false,
		?string $sequence = null,
	): WriteResult {
		return $this->writeExecutor->executeInsertOrMatch($command, $uniqueKeys, $match, $autoIncrement, $sequence);
	}

	/**
	 * Updates a row by its unique, stable physical key in the current transaction.
	 * Returning columns are read after the UPDATE using the key and optional postconditions.
	 * Non-empty postconditions require a returning projection.
	 *
	 * @param array<string, bool|float|int|string> $key Physical columns and converted values.
	 */
	public function executeUpdateByKey(
		PersistenceCommand $command,
		array $key,
		?ConditionList $postConditions = null,
	): WriteResult {
		return $this->writeExecutor->executeUpdateByKey($command, $key, $postConditions);
	}

	/**
	 * Deletes one row by its unique physical key and returns the requested previous values.
	 *
	 * @param array<string, bool|float|int|string> $key Physical columns and converted values.
	 */
	public function executeDeleteByKey(PersistenceCommand $command, array $key): WriteResult
	{
		return $this->writeExecutor->executeDeleteByKey($command, $key);
	}

	/**
	 * Parameterized SQL execution escape hatch.
	 *
	 * @param list<mixed> $params
	 */
	public function sql(string $sql, array $params = []): int
	{
		return $this->connection->execute($sql, $params);
	}

	/**
	 * @param list<mixed> $params
	 * @return list<array<string, mixed>>
	 */
	public function fetchAll(string $sql, array $params = []): array
	{
		return $this->connection->fetchAll($sql, $params);
	}

	/**
	 * @param list<mixed> $params
	 * @return array<string, mixed>|null
	 */
	public function fetchOne(string $sql, array $params = []): ?array
	{
		return $this->connection->fetchOne($sql, $params);
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function transaction(callable $callback): mixed
	{
		return $this->connection->transaction($callback);
	}
}
