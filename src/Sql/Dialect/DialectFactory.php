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
		$family = $connection->family();
		if (! $connection instanceof PdoConnection) {
			return self::forFamily($family);
		}

		$insertReturning = $connection->insertReturningOverride();
		$version = $connection->serverVersion();
		if ($family === DatabaseFamily::MariaDB) {
			if (preg_match('/\A(?:5\.5\.5-)?([0-9]+\.[0-9]+\.[0-9]+)(?=[-+~\s]|\z)/', $version ?? '', $parts) !== 1) {
				return self::forFamily($family, $insertReturning ?? false);
			}

			$mariaDbVersion = $parts[1];
			return new MySqlDialect(
				$family,
				$insertReturning ?? version_compare($mariaDbVersion, '10.5.0', '>='),
				updateReturning: version_compare($mariaDbVersion, '13.0.1', '>='),
				deleteReturning: version_compare($mariaDbVersion, '10.0.5', '>='),
			);
		}

		if ($family === DatabaseFamily::Sqlite && $version !== null) {
			$native = version_compare($version, '3.35.0', '>=');

			return new SqliteDialect($insertReturning ?? $native, $native);
		}

		return self::forFamily($family, $insertReturning);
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
