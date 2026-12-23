<?php

declare(strict_types=1);

namespace ON\Database\Schema\Introspector;

use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedDialectException;

final class SchemaIntrospectorFactory
{
	public static function forConnection(ConnectionInterface $connection): SchemaIntrospectorInterface
	{
		return match ($connection->family()) {
			DatabaseFamily::Sqlite => new SqliteSchemaIntrospector(),
			DatabaseFamily::MySQL, DatabaseFamily::MariaDB => new MySqlSchemaIntrospector(),
			DatabaseFamily::PostgreSQL => new PostgresSchemaIntrospector(),
			default => throw UnsupportedDialectException::forFamily($connection->family(), 'schema introspection'),
		};
	}
}
