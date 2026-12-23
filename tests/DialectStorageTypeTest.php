<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\DatabaseFamily;
use ON\Database\Sql\Dialect\DialectInterface;
use ON\Database\Sql\Dialect\MySqlDialect;
use ON\Database\Sql\Dialect\PostgresDialect;
use ON\Database\Sql\Dialect\SqliteDialect;
use ON\Database\Sql\Dialect\SqlServerDialect;
use ON\Database\Schema\StorageType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Adapted from guilhermeaiolfi/overnight-data, 251502cc (MIT). */
final class DialectStorageTypeTest extends TestCase
{
	/**
	 * @return iterable<string, array{DialectInterface, StorageType, string}>
	 */
	public static function dialectStorageTypeCases(): iterable
	{
		$mysql = new MySqlDialect();
		$mariadb = new MySqlDialect(DatabaseFamily::MariaDB);
		$postgres = new PostgresDialect();
		$sqlite = new SqliteDialect();
		$sqlserver = new SqlServerDialect();

		foreach (['mysql' => $mysql, 'mariadb' => $mariadb] as $name => $dialect) {
			yield "{$name} int" => [$dialect, StorageType::int(), 'INT'];
			yield "{$name} int unsigned" => [$dialect, StorageType::int(unsigned: true), 'INT UNSIGNED'];
			yield "{$name} bigint" => [$dialect, StorageType::bigint(), 'BIGINT'];
			yield "{$name} bigint unsigned" => [$dialect, StorageType::bigint(unsigned: true), 'BIGINT UNSIGNED'];
			yield "{$name} float" => [$dialect, StorageType::float(), 'DOUBLE'];
			yield "{$name} float unsigned" => [$dialect, StorageType::float(unsigned: true), 'DOUBLE UNSIGNED'];
			yield "{$name} decimal default" => [$dialect, StorageType::decimal(), 'DECIMAL(10, 2)'];
			yield "{$name} decimal precision" => [$dialect, StorageType::decimal(8), 'DECIMAL(8)'];
			yield "{$name} decimal precision scale unsigned" => [$dialect, StorageType::decimal(12, 4, true), 'DECIMAL(12, 4) UNSIGNED'];
			yield "{$name} bool" => [$dialect, StorageType::bool(), 'TINYINT(1)'];
			yield "{$name} string default" => [$dialect, StorageType::string(), 'VARCHAR(255)'];
			yield "{$name} string 64" => [$dialect, StorageType::string(64), 'VARCHAR(64)'];
			yield "{$name} text" => [$dialect, StorageType::text(), 'TEXT'];
			yield "{$name} binary default" => [$dialect, StorageType::binary(), 'BLOB'];
			yield "{$name} binary 32" => [$dialect, StorageType::binary(32), 'VARBINARY(32)'];
			yield "{$name} date" => [$dialect, StorageType::date(), 'DATE'];
			yield "{$name} datetime default" => [$dialect, StorageType::datetime(), 'DATETIME'];
			yield "{$name} datetime 6" => [$dialect, StorageType::datetime(6), 'DATETIME(6)'];
			yield "{$name} time default" => [$dialect, StorageType::time(), 'TIME'];
			yield "{$name} time 3" => [$dialect, StorageType::time(3), 'TIME(3)'];
			yield "{$name} json" => [$dialect, StorageType::json(), 'JSON'];
			yield "{$name} uuid" => [$dialect, StorageType::uuid(), 'CHAR(36)'];
		}

		yield 'postgres int' => [$postgres, StorageType::int(), 'INTEGER'];
		yield 'postgres bigint' => [$postgres, StorageType::bigint(), 'BIGINT'];
		yield 'postgres float' => [$postgres, StorageType::float(), 'DOUBLE PRECISION'];
		yield 'postgres decimal default' => [$postgres, StorageType::decimal(), 'NUMERIC'];
		yield 'postgres decimal precision' => [$postgres, StorageType::decimal(8), 'NUMERIC(8)'];
		yield 'postgres decimal precision scale' => [$postgres, StorageType::decimal(12, 4), 'NUMERIC(12, 4)'];
		yield 'postgres bool' => [$postgres, StorageType::bool(), 'BOOLEAN'];
		yield 'postgres string unbounded' => [$postgres, StorageType::string(), 'TEXT'];
		yield 'postgres string 64' => [$postgres, StorageType::string(64), 'VARCHAR(64)'];
		yield 'postgres text' => [$postgres, StorageType::text(), 'TEXT'];
		yield 'postgres binary' => [$postgres, StorageType::binary(32), 'BYTEA'];
		yield 'postgres date' => [$postgres, StorageType::date(), 'DATE'];
		yield 'postgres datetime default' => [$postgres, StorageType::datetime(), 'TIMESTAMP'];
		yield 'postgres datetime 6' => [$postgres, StorageType::datetime(6), 'TIMESTAMP(6)'];
		yield 'postgres time default' => [$postgres, StorageType::time(), 'TIME'];
		yield 'postgres time 3' => [$postgres, StorageType::time(3), 'TIME(3)'];
		yield 'postgres json' => [$postgres, StorageType::json(), 'JSONB'];
		yield 'postgres uuid' => [$postgres, StorageType::uuid(), 'UUID'];

		yield 'sqlite int' => [$sqlite, StorageType::int(), 'INTEGER'];
		yield 'sqlite bigint' => [$sqlite, StorageType::bigint(), 'INTEGER'];
		yield 'sqlite bool' => [$sqlite, StorageType::bool(), 'INTEGER'];
		yield 'sqlite float' => [$sqlite, StorageType::float(), 'REAL'];
		yield 'sqlite decimal' => [$sqlite, StorageType::decimal(12, 4), 'TEXT'];
		yield 'sqlite string' => [$sqlite, StorageType::string(64), 'TEXT'];
		yield 'sqlite text' => [$sqlite, StorageType::text(), 'TEXT'];
		yield 'sqlite binary' => [$sqlite, StorageType::binary(), 'BLOB'];
		yield 'sqlite date' => [$sqlite, StorageType::date(), 'TEXT'];
		yield 'sqlite datetime' => [$sqlite, StorageType::datetime(), 'TEXT'];
		yield 'sqlite time' => [$sqlite, StorageType::time(), 'TEXT'];
		yield 'sqlite json' => [$sqlite, StorageType::json(), 'TEXT'];
		yield 'sqlite uuid' => [$sqlite, StorageType::uuid(), 'TEXT'];

		yield 'sqlserver int' => [$sqlserver, StorageType::int(), 'INT'];
		yield 'sqlserver bigint' => [$sqlserver, StorageType::bigint(), 'BIGINT'];
		yield 'sqlserver float' => [$sqlserver, StorageType::float(), 'FLOAT'];
		yield 'sqlserver decimal default' => [$sqlserver, StorageType::decimal(), 'DECIMAL(18, 2)'];
		yield 'sqlserver decimal precision' => [$sqlserver, StorageType::decimal(8), 'DECIMAL(8)'];
		yield 'sqlserver decimal precision scale' => [$sqlserver, StorageType::decimal(12, 4), 'DECIMAL(12, 4)'];
		yield 'sqlserver bool' => [$sqlserver, StorageType::bool(), 'BIT'];
		yield 'sqlserver string unbounded' => [$sqlserver, StorageType::string(), 'NVARCHAR(MAX)'];
		yield 'sqlserver string 64' => [$sqlserver, StorageType::string(64), 'NVARCHAR(64)'];
		yield 'sqlserver text' => [$sqlserver, StorageType::text(), 'NVARCHAR(MAX)'];
		yield 'sqlserver binary default' => [$sqlserver, StorageType::binary(), 'VARBINARY(MAX)'];
		yield 'sqlserver binary 32' => [$sqlserver, StorageType::binary(32), 'VARBINARY(32)'];
		yield 'sqlserver date' => [$sqlserver, StorageType::date(), 'DATE'];
		yield 'sqlserver datetime default' => [$sqlserver, StorageType::datetime(), 'DATETIME2'];
		yield 'sqlserver datetime 6' => [$sqlserver, StorageType::datetime(6), 'DATETIME2(6)'];
		yield 'sqlserver time default' => [$sqlserver, StorageType::time(), 'TIME'];
		yield 'sqlserver time 3' => [$sqlserver, StorageType::time(3), 'TIME(3)'];
		yield 'sqlserver json' => [$sqlserver, StorageType::json(), 'NVARCHAR(MAX)'];
		yield 'sqlserver uuid' => [$sqlserver, StorageType::uuid(), 'UNIQUEIDENTIFIER'];
	}

	#[DataProvider('dialectStorageTypeCases')]
	public function testCompilesCanonicalStorageTypesPerDialect(
		DialectInterface $dialect,
		StorageType $type,
		string $expected,
	): void {
		self::assertSame($expected, $dialect->compileStorageType($type));
	}
}
