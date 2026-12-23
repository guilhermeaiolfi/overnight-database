<?php

declare(strict_types=1);

namespace ON\Database\Schema\Introspector;

use ON\Database\ConnectionInterface;
use ON\Database\Schema\ColumnSchema;
use ON\Database\Schema\TableSchema;

final class PostgresSchemaIntrospector implements SchemaIntrospectorInterface
{
	public function tableExists(ConnectionInterface $connection, string $qualifiedTable): bool
	{
		return $connection->fetchOne(
			'SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ? LIMIT 1',
			[$qualifiedTable],
		) !== null;
	}

	public function introspectTable(ConnectionInterface $connection, string $qualifiedTable): ?TableSchema
	{
		$exists = $connection->fetchOne(
			'SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?',
			[$qualifiedTable],
		);

		if ($exists === null) {
			return null;
		}

		$columns = [];
		foreach ($connection->fetchAll(
			'SELECT column_name, data_type, is_nullable, column_default, is_identity
			 FROM information_schema.columns
			 WHERE table_schema = current_schema() AND table_name = ?
			 ORDER BY ordinal_position',
			[$qualifiedTable],
		) as $row) {
			$name = (string) $row['column_name'];
			$columns[$name] = new ColumnSchema(
				name: $name,
				rawType: (string) $row['data_type'],
				nullable: strtoupper((string) $row['is_nullable']) === 'YES',
				hasDefault: array_key_exists('column_default', $row) && $row['column_default'] !== null,
				default: $row['column_default'] ?? null,
				autoIncrement: strtoupper((string) ($row['is_identity'] ?? 'NO')) === 'YES',
			);
		}

		$primaryKey = [];
		foreach ($connection->fetchAll(
			"SELECT kcu.column_name
			 FROM information_schema.table_constraints tc
			 INNER JOIN information_schema.key_column_usage kcu
			   ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema
			 WHERE tc.table_schema = current_schema()
			   AND tc.table_name = ?
			   AND tc.constraint_type = 'PRIMARY KEY'
			 ORDER BY kcu.ordinal_position",
			[$qualifiedTable],
		) as $row) {
			$primaryKey[] = (string) $row['column_name'];
		}

		return new TableSchema(
			name: $qualifiedTable,
			columns: $columns,
			primaryKey: $primaryKey,
		);
	}
}
