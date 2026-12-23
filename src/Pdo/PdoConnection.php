<?php

declare(strict_types=1);

namespace ON\Database\Pdo;

use BackedEnum;
use DateTimeInterface;
use ON\Database\ConnectionConfig;
use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\TransactionException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * PDO-backed connection supporting parameterized queries and nested savepoint transactions.
 *
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 */
final class PdoConnection implements ConnectionInterface
{
	private readonly DatabaseFamily $family;

	private readonly ?string $serverVersion;

	/** @var array<int, mixed> */
	private readonly array $statementOptions;

	private int $transactionDepth = 0;

	public function __construct(
		private readonly PDO $pdo,
		private readonly string $tablePrefix = '',
		private readonly ?bool $insertReturning = null,
	) {
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->setAttribute(PDO::ATTR_CASE, PDO::CASE_NATURAL);
		$driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

		if (in_array($driver, ['mysql', 'pgsql'], true)) {
			$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
		}
		$this->statementOptions = $driver === 'sqlsrv' ? [PDO::ATTR_EMULATE_PREPARES => false] : [];

		try {
			$version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
		} catch (PDOException) {
			$version = null;
		}

		$this->serverVersion = is_string($version) ? $version : null;
		$this->family = $driver === 'mysql' && stripos($this->serverVersion ?? '', 'MariaDB') !== false
			? DatabaseFamily::MariaDB
			: DatabaseFamily::fromDriverType($driver);
	}

	public static function connect(ConnectionConfig $config): self
	{
		return new self(
			new PDO($config->dsn, $config->username, $config->password, $config->options),
			$config->tablePrefix,
			$config->insertReturning,
		);
	}

	public static function sqliteMemory(string $tablePrefix = '', bool $enableForeignKeys = true): self
	{
		$connection = self::connect(ConnectionConfig::sqliteMemory($tablePrefix));
		if ($enableForeignKeys) {
			$connection->execute('PRAGMA foreign_keys = ON');
		}

		return $connection;
	}

	public function family(): DatabaseFamily
	{
		return $this->family;
	}

	public function tablePrefix(): string
	{
		return $this->tablePrefix;
	}

	public function nativeDriver(): PDO
	{
		return $this->pdo;
	}

	public function serverVersion(): ?string
	{
		return $this->serverVersion;
	}

	public function insertReturningOverride(): ?bool
	{
		return $this->insertReturning;
	}

	public function fetchAll(string $sql, array $params = []): array
	{
		$statement = $this->prepareAndExecute($sql, $params);

		try {
			/** @var list<array<string, mixed>> $rows */
			$rows = $statement->fetchAll(PDO::FETCH_ASSOC);

			return $rows;
		} finally {
			$statement->closeCursor();
		}
	}

	public function fetchOne(string $sql, array $params = []): ?array
	{
		$statement = $this->prepareAndExecute($sql, $params);

		try {
			$row = $statement->fetch(PDO::FETCH_ASSOC);

			/** @var array<string, mixed>|null $result */
			$result = is_array($row) ? $row : null;

			return $result;
		} finally {
			$statement->closeCursor();
		}
	}

	public function iterate(string $sql, array $params = []): iterable
	{
		$statement = $this->prepareAndExecute($sql, $params);

		try {
			while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
				/** @var array<string, mixed> $row */
				yield $row;
			}
		} finally {
			$statement->closeCursor();
		}
	}

	public function execute(string $sql, array $params = []): int
	{
		$statement = $this->prepareAndExecute($sql, $params);

		try {
			return $statement->rowCount();
		} finally {
			$statement->closeCursor();
		}
	}

	public function lastInsertId(?string $sequence = null): string|false
	{
		return $this->pdo->lastInsertId($sequence);
	}

	public function isInTransaction(): bool
	{
		return $this->pdo->inTransaction();
	}

	public function transaction(callable $callback): mixed
	{
		$nested = $this->pdo->inTransaction();
		$savepoint = null;

		if (! $nested) {
			$this->pdo->beginTransaction();
			$this->transactionDepth = 1;
		} else {
			$this->transactionDepth++;
			$savepoint = 'on_sp_' . $this->transactionDepth;
			$this->executeSavepoint('SAVEPOINT ' . $savepoint);
		}

		try {
			$result = $callback();

			if (! $this->pdo->inTransaction()) {
				throw new TransactionException(
					'Active database transaction ended unexpectedly before commit (for example via manual commit/rollBack or implicit DDL commit).',
				);
			}

			if (! $nested) {
				$this->pdo->commit();
			} elseif ($savepoint !== null) {
				$this->releaseSavepoint($savepoint);
			}

			return $result;
		} catch (Throwable $e) {
			if ($this->pdo->inTransaction()) {
				if (! $nested) {
					$this->pdo->rollBack();
				} elseif ($savepoint !== null) {
					$this->rollbackSavepoint($savepoint);
				}
			}

			throw $e;
		} finally {
			$this->transactionDepth = max(0, $this->transactionDepth - 1);
		}
	}

	/**
	 * @param list<mixed> $params
	 */
	private function prepareAndExecute(string $sql, array $params): PDOStatement
	{
		try {
			$statement = $this->pdo->prepare($sql, $this->statementOptions);

			foreach ($params as $index => $value) {
				$position = $index + 1;
				$normalized = $this->normalizeParameter($value);

				if ($normalized === null) {
					$statement->bindValue($position, null, PDO::PARAM_NULL);
				} elseif (is_bool($normalized)) {
					if ($this->family === DatabaseFamily::Sqlite) {
						$statement->bindValue($position, $normalized ? 1 : 0, PDO::PARAM_INT);
					} else {
						$statement->bindValue($position, $normalized, PDO::PARAM_BOOL);
					}
				} elseif (is_int($normalized)) {
					$statement->bindValue($position, $normalized, PDO::PARAM_INT);
				} else {
					$statement->bindValue($position, (string) $normalized, PDO::PARAM_STR);
				}
			}

			$statement->execute();

			return $statement;
		} catch (PDOException $e) {
			throw new QueryExecutionException(
				sprintf('SQL execution failed: %s [SQL: %s]', $e->getMessage(), $sql),
				$sql,
				$params,
				$e,
			);
		}
	}

	private function normalizeParameter(mixed $value): mixed
	{
		if ($value instanceof BackedEnum) {
			return $value->value;
		}

		if ($value instanceof DateTimeInterface) {
			return $value->format('Y-m-d H:i:s');
		}

		return $value;
	}

	private function executeSavepoint(string $sql): void
	{
		if ($this->family === DatabaseFamily::SqlServer) {
			$name = substr($sql, strlen('SAVEPOINT '));
			$this->pdo->exec('SAVE TRANSACTION ' . $name);

			return;
		}

		$this->pdo->exec($sql);
	}

	private function releaseSavepoint(string $name): void
	{
		if ($this->family === DatabaseFamily::SqlServer) {
			return;
		}

		$this->pdo->exec('RELEASE SAVEPOINT ' . $name);
	}

	private function rollbackSavepoint(string $name): void
	{
		if ($this->family === DatabaseFamily::SqlServer) {
			$this->pdo->exec('ROLLBACK TRANSACTION ' . $name);

			return;
		}

		$this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $name);
	}
}
