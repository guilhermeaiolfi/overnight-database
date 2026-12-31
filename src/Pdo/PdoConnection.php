<?php

declare(strict_types=1);

namespace ON\Database\Pdo;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use ON\Database\ConnectionConfig;
use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\TransactionException;
use ON\Database\Exception\UniqueConstraintViolation;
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
	private bool $updateReportsMatchedRows = false;

	/** An indeterminate inner transaction must prevent enclosing callbacks from committing. */
	private ?TransactionException $rollbackOnly = null;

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
		$connection = new self(
			new PDO($config->dsn, $config->username, $config->password, $config->options),
			$config->tablePrefix,
			$config->insertReturning,
		);
		// Persistent PDO handles can reuse a connection opened with different client flags.
		$connection->updateReportsMatchedRows = $connection->family->isMySqlFamily()
			&& ($config->options[PDO::MYSQL_ATTR_FOUND_ROWS] ?? false) === true
			&& $connection->pdo->getAttribute(PDO::ATTR_PERSISTENT) === false;

		return $connection;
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

	/** Whether connect() established MySQL found-row counting for UPDATE. */
	public function updateReportsMatchedRows(): bool
	{
		return $this->updateReportsMatchedRows;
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
		$this->throwIfRollbackOnly();

		$savepoint = null;
		if ($this->pdo->inTransaction()) {
			$savepoint = 'on_sp_' . ($this->transactionDepth + 1);
			$this->savepointSql('SAVEPOINT', 'SAVE TRANSACTION', $savepoint);
		} elseif (! $this->pdo->beginTransaction()) {
			throw new TransactionException('Could not start a database transaction.');
		}

		++$this->transactionDepth;
		try {
			try {
				$result = $callback();
				$this->throwIfRollbackOnly();
				if ($this->pdo->inTransaction()) {
					if ($savepoint !== null) {
						$this->savepointSql('RELEASE SAVEPOINT', null, $savepoint);
					} elseif (! $this->pdo->commit()) {
						throw new TransactionException('Database commit was not confirmed.');
					}

					return $result;
				}
			} catch (Throwable $cause) {
				$this->rollbackAfterFailure($savepoint, $cause);
			}

			throw $this->rollbackOnly = new TransactionException(
				'Active database transaction ended unexpectedly before commit (for example via manual commit/rollBack or implicit DDL commit).',
				indeterminate: true,
			);
		} finally {
			if (--$this->transactionDepth === 0) {
				$this->rollbackOnly = null;
			}
		}
	}

	private function throwIfRollbackOnly(): void
	{
		if ($this->rollbackOnly !== null) {
			throw $this->rollbackOnly;
		}
	}

	private function rollbackAfterFailure(?string $savepoint, Throwable $cause): never
	{
		try {
			$active = $this->pdo->inTransaction();
			if ($active) {
				if ($savepoint !== null) {
					$this->savepointSql('ROLLBACK TO SAVEPOINT', 'ROLLBACK TRANSACTION', $savepoint);
				} elseif (! $this->pdo->rollBack()) {
					throw new TransactionException('Database rollback was not confirmed.');
				}
			}
		} catch (Throwable $rollbackFailure) {
			throw $this->rollbackOnly = new TransactionException(
				'Transaction failed and rollback could not be confirmed.',
				previous: $cause,
				rollbackFailure: $rollbackFailure,
				indeterminate: true,
			);
		}

		if (! $active && $cause !== $this->rollbackOnly) {
			throw $this->rollbackOnly = new TransactionException(
				'Transaction failed and there is no active database transaction to roll back.',
				previous: $cause,
				indeterminate: true,
			);
		}

		throw $cause;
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
				} elseif (is_resource($normalized)) {
					$statement->bindValue($position, $normalized, PDO::PARAM_LOB);
				} elseif (is_int($normalized)) {
					$statement->bindValue($position, $normalized, PDO::PARAM_INT);
				} else {
					$statement->bindValue($position, (string) $normalized, PDO::PARAM_STR);
				}
			}

			$statement->execute();

			return $statement;
		} catch (PDOException $e) {
			$message = sprintf('SQL execution failed: %s [SQL: %s]', $e->getMessage(), $sql);
			$detail = $e->errorInfo[2] ?? '';
			if ($this->family === DatabaseFamily::Sqlite && ($e->errorInfo[1] ?? null) === 19
				&& str_starts_with($detail, 'UNIQUE constraint failed: ')) {
				if (! preg_match('/^UNIQUE constraint failed: (?!index \x27)([^.]+)\.(.+)$/D', $detail, $parts)) {
					throw new UniqueConstraintViolation($message, $sql, $params, $e);
				}
				$columns = explode(', ' . $parts[1] . '.', $parts[2]);

				throw new UniqueConstraintViolation($message, $sql, $params, $e, $parts[1], $columns);
			}
			if ($this->family->isMySqlFamily() && ($e->errorInfo[1] ?? null) === 1062) {
				// MariaDB and older MySQL report just the index name, which can itself contain dots.
				if ($this->family === DatabaseFamily::MySQL && version_compare($this->serverVersion ?? '0', '8.0.19', '>=')) {
					preg_match("/ for key '([^'.]+)\\.[^']+'$/D", $detail, $parts);
				}

				throw new UniqueConstraintViolation($message, $sql, $params, $e, $parts[1] ?? null);
			}
			if ($this->family === DatabaseFamily::PostgreSQL && $e->getCode() === '23505') {
				throw new UniqueConstraintViolation($message, $sql, $params, $e);
			}

			throw new QueryExecutionException($message, $sql, $params, $e);
		}
	}

	private function normalizeParameter(mixed $value): mixed
	{
		if ($value instanceof BackedEnum) {
			return $value->value;
		}

		if ($value instanceof DateTimeInterface) {
			return DateTimeImmutable::createFromInterface($value)
				->setTimezone(new DateTimeZone('UTC'))
				->format('Y-m-d H:i:s');
		}

		return $value;
	}

	private function savepointSql(string $operation, ?string $sqlServerOperation, string $name): void
	{
		$sql = $this->family === DatabaseFamily::SqlServer ? $sqlServerOperation : $operation;
		if ($sql !== null && $this->pdo->exec($sql . ' ' . $name) === false) {
			throw new TransactionException($sql . ' failed.');
		}
	}
}
