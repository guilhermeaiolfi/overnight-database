<?php

declare(strict_types=1);

namespace ON\Database\Schema\Introspector;

use ON\Database\ConnectionInterface;
use ON\Database\Schema\ColumnSchema;
use ON\Database\Schema\ForeignKeyAction;
use ON\Database\Schema\ForeignKeySchema;
use ON\Database\Schema\IndexSchema;
use ON\Database\Schema\TableSchema;

final class MySqlSchemaIntrospector implements SchemaIntrospectorInterface
{
	public function tableExists(ConnectionInterface $connection, string $qualifiedTable): bool
	{
		return $connection->fetchOne(
			'SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
			[$qualifiedTable],
		) !== null;
	}

	public function introspectTable(ConnectionInterface $connection, string $qualifiedTable): ?TableSchema
	{
		$tableRow = $connection->fetchOne(
			'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
			[$qualifiedTable],
		);

		if ($tableRow === null) {
			return null;
		}

		$columns = [];
		foreach ($connection->fetchAll(
			'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME
			 FROM INFORMATION_SCHEMA.COLUMNS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
			 ORDER BY ORDINAL_POSITION',
			[$qualifiedTable],
		) as $row) {
			$name = (string) $row['COLUMN_NAME'];
			$extra = strtolower((string) ($row['EXTRA'] ?? ''));
			$columns[$name] = new ColumnSchema(
				name: $name,
				rawType: (string) $row['COLUMN_TYPE'],
				nullable: strtoupper((string) $row['IS_NULLABLE']) === 'YES',
				hasDefault: array_key_exists('COLUMN_DEFAULT', $row) && $row['COLUMN_DEFAULT'] !== null,
				default: $row['COLUMN_DEFAULT'] ?? null,
				autoIncrement: str_contains($extra, 'auto_increment'),
				charset: is_string($row['CHARACTER_SET_NAME'] ?? null) ? $row['CHARACTER_SET_NAME'] : null,
				collation: is_string($row['COLLATION_NAME'] ?? null) ? $row['COLLATION_NAME'] : null,
			);
		}

		$primaryKey = [];
		$indexMap = [];
		foreach ($connection->fetchAll(
			'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX
			 FROM INFORMATION_SCHEMA.STATISTICS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
			 ORDER BY INDEX_NAME, SEQ_IN_INDEX',
			[$qualifiedTable],
		) as $row) {
			$idxName = (string) $row['INDEX_NAME'];
			$colName = (string) $row['COLUMN_NAME'];
			if ($idxName === 'PRIMARY') {
				$primaryKey[] = $colName;
				continue;
			}
			$indexMap[$idxName]['unique'] = ((int) $row['NON_UNIQUE']) === 0;
			$indexMap[$idxName]['columns'][] = $colName;
		}

		$indexes = [];
		foreach ($indexMap as $idxName => $meta) {
			$indexes[] = new IndexSchema($idxName, $meta['columns'], $meta['unique']);
		}

		$fkMap = [];
		foreach ($connection->fetchAll(
			'SELECT kcu.CONSTRAINT_NAME, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME,
			        rc.DELETE_RULE, rc.UPDATE_RULE
			 FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE kcu
			 INNER JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS rc
			   ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
			  AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
			  AND rc.TABLE_NAME = kcu.TABLE_NAME
			 WHERE kcu.TABLE_SCHEMA = DATABASE()
			   AND kcu.TABLE_NAME = ?
			   AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
			 ORDER BY kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION',
			[$qualifiedTable],
		) as $row) {
			$fkName = (string) $row['CONSTRAINT_NAME'];
			$fkMap[$fkName]['columns'][] = (string) $row['COLUMN_NAME'];
			$fkMap[$fkName]['refTable'] = (string) $row['REFERENCED_TABLE_NAME'];
			$fkMap[$fkName]['refColumns'][] = (string) $row['REFERENCED_COLUMN_NAME'];
			$fkMap[$fkName]['onDelete'] = (string) ($row['DELETE_RULE'] ?? 'NO ACTION');
			$fkMap[$fkName]['onUpdate'] = (string) ($row['UPDATE_RULE'] ?? 'NO ACTION');
		}

		$foreignKeys = [];
		foreach ($fkMap as $fkName => $meta) {
			$foreignKeys[] = new ForeignKeySchema(
				name: $fkName,
				columns: $meta['columns'],
				referencedTable: $meta['refTable'],
				referencedColumns: $meta['refColumns'],
				onDelete: ForeignKeyAction::tryFrom(strtoupper($meta['onDelete'])) ?? ForeignKeyAction::NO_ACTION,
				onUpdate: ForeignKeyAction::tryFrom(strtoupper($meta['onUpdate'])) ?? ForeignKeyAction::NO_ACTION,
			);
		}

		$collation = is_string($tableRow['TABLE_COLLATION'] ?? null) ? $tableRow['TABLE_COLLATION'] : null;
		$charset = $collation !== null && str_contains($collation, '_')
			? substr($collation, 0, (int) strpos($collation, '_'))
			: null;

		return new TableSchema(
			name: $qualifiedTable,
			columns: $columns,
			primaryKey: $primaryKey,
			indexes: $indexes,
			foreignKeys: $foreignKeys,
			engine: is_string($tableRow['ENGINE'] ?? null) ? $tableRow['ENGINE'] : null,
			charset: $charset,
			collation: $collation,
		);
	}
}
