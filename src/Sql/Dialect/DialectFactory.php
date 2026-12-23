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

		if ($insertReturning === null && $connection instanceof PdoConnection) {
			$version = $connection->serverVersion();
			if ($connection->family() === DatabaseFamily::MariaDB) {
				$insertReturning = $version !== null
					&& preg_match('/^(?:5\.5\.5-)?([0-9]+\.[0-9]+\.[0-9]+)/', $version, $parts) === 1
					&& version_compare($parts[1], '10.5.0', '>=');
			} elseif ($connection->family() === DatabaseFamily::Sqlite && $version !== null) {
				$insertReturning = version_compare($version, '3.35.0', '>=');
			}
		}

		return self::forFamily($connection->family(), $insertReturning);
	}

	public static function forFamily(DatabaseFamily $family, ?bool $insertReturning = null): DialectInterface
	{
		return match ($family) {
			DatabaseFamily::Sqlite => new SqliteDialect($insertReturning ?? true),
			DatabaseFamily::MySQL => new MySqlDialect(DatabaseFamily::MySQL, $insertReturning),
			DatabaseFamily::MariaDB => new MySqlDialect(DatabaseFamily::MariaDB, $insertReturning),
			DatabaseFamily::PostgreSQL => new PostgresDialect(),
			DatabaseFamily::SqlServer => new SqlServerDialect($insertReturning ?? true),
			default => throw UnsupportedDialectException::forFamily($family),
		};
	}
}
