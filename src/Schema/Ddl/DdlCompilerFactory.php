<?php

declare(strict_types=1);

namespace ON\Database\Schema\Ddl;

use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedDialectException;
use ON\Database\Sql\Dialect\DialectFactory;
use ON\Database\Sql\Dialect\DialectInterface;

final class DdlCompilerFactory
{
	public static function forConnection(ConnectionInterface $connection): DdlCompilerInterface
	{
		return self::forDialect(DialectFactory::forConnection($connection));
	}

	public static function forDialect(DialectInterface $dialect): DdlCompilerInterface
	{
		return match ($dialect->family()) {
			DatabaseFamily::Sqlite => new SqliteDdlCompiler($dialect),
			DatabaseFamily::MySQL, DatabaseFamily::MariaDB => new MySqlDdlCompiler($dialect),
			DatabaseFamily::PostgreSQL => new PostgresDdlCompiler($dialect),
			default => throw UnsupportedDialectException::forFamily($dialect->family(), 'DDL compilation'),
		};
	}
}
