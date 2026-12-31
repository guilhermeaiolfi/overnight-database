<?php

declare(strict_types=1);

namespace ON\Database\Pdo;

use ON\Database\ConnectionConfig;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use PDO;
use PDOException;
use PDOStatement;

/** @internal PDO behavior selected once per connection. */
readonly class Driver
{
	public const array STATEMENT_OPTIONS = [];
	public const string SAVEPOINT = 'SAVEPOINT';
	public const ?string RELEASE_SAVEPOINT = 'RELEASE SAVEPOINT';
	public const string ROLLBACK_TO_SAVEPOINT = 'ROLLBACK TO SAVEPOINT';

	protected function __construct(public DatabaseFamily $family, public ?string $serverVersion)
	{
	}

	public static function forConnection(PDO $pdo): self
	{
		$name = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
		try {
			$version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
		} catch (PDOException) {
			$version = null;
		}
		$version = is_string($version) ? $version : null;

		return match ($name) {
			'mysql' => new MySqlDriver($pdo, $version),
			'pgsql' => new PostgresDriver($pdo, $version),
			'sqlite' => new SqliteDriver(DatabaseFamily::Sqlite, $version),
			'sqlsrv' => new SqlServerDriver(DatabaseFamily::SqlServer, $version),
			default => new self(DatabaseFamily::fromDriverType($name), $version),
		};
	}

	public function reportsMatchedRows(PDO $pdo, ConnectionConfig $config): bool
	{
		return false;
	}

	public function bindBoolean(PDOStatement $statement, int $position, bool $value): void
	{
		$statement->bindValue($position, $value, PDO::PARAM_BOOL);
	}

	/** @param list<mixed> $parameters */
	public function queryException(PDOException $error, string $sql, array $parameters): QueryExecutionException
	{
		return new QueryExecutionException(self::message($error, $sql), $sql, $parameters, $error);
	}

	protected static function message(PDOException $error, string $sql): string
	{
		return sprintf('SQL execution failed: %s [SQL: %s]', $error->getMessage(), $sql);
	}
}
