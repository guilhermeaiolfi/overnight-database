<?php

declare(strict_types=1);

namespace ON\Database\Sql\Dialect;

use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedDialectException;
use ON\Database\Pdo\PdoConnection;

final class DialectFactory
{
	public static function forConnection(ConnectionInterface $connection): DialectInterface
	{
		$insertReturning = $connection instanceof PdoConnection ? $connection->insertReturningOverride() : null;

		return self::forFamily($connection->family(), $insertReturning);
	}

	public static function forFamily(DatabaseFamily $family, ?bool $insertReturning = null): DialectInterface
	{
		return match ($family) {
			DatabaseFamily::Sqlite => new SqliteDialect(),
			DatabaseFamily::MySQL => new MySqlDialect(DatabaseFamily::MySQL, $insertReturning),
			DatabaseFamily::MariaDB => new MySqlDialect(DatabaseFamily::MariaDB, $insertReturning),
			DatabaseFamily::PostgreSQL => new PostgresDialect(),
			DatabaseFamily::SqlServer => new SqlServerDialect(),
			default => throw UnsupportedDialectException::forFamily($family),
		};
	}
}
