<?php

declare(strict_types=1);

namespace ON\Database\Schema\Introspector;

use ON\Database\ConnectionInterface;
use ON\Database\Schema\ColumnSchema;
use ON\Database\Schema\ForeignKeyAction;
use ON\Database\Schema\ForeignKeySchema;
use ON\Database\Schema\IndexSchema;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Schema\TableSchema;

final class SqliteSchemaIntrospector implements SchemaIntrospectorInterface
{
	public function tableExists(ConnectionInterface $connection, string $qualifiedTable): bool
	{
		return $connection->fetchOne(
			"SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1",
			[$qualifiedTable],
		) !== null;
	}

	public function introspectTable(ConnectionInterface $connection, string $qualifiedTable): ?TableSchema
	{
		$exists = $connection->fetchOne(
			"SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name = ?",
			[$qualifiedTable],
		);

		if ($exists === null) {
			return null;
		}

		$createSql = is_string($exists['sql'] ?? null) ? $exists['sql'] : '';
		$quoted = '"' . str_replace('"', '""', $qualifiedTable) . '"';

		// Ignore quoted names, string defaults and comments before checking the actual key clause.
		$tokens = preg_replace(
			<<<'SQL'
			~'(?:''|[^'])*'|"(?:""|[^"])*"|`(?:``|[^`])*`|\[[^\]]*\]|--[^\r\n]*|/\*.*?\*/~s
			SQL,
			' ',
			$createSql,
		);
		$hasAutoIncrement = preg_match(
			'/\bPRIMARY\s+KEY(?:\s+(?:ASC|DESC))?(?:\s+ON\s+CONFLICT\s+\w+)?\s+AUTOINCREMENT\b/i',
			$tokens ?? '',
		) === 1;

		$columns = [];
		$pkCols = [];
		foreach ($connection->fetchAll("PRAGMA table_info({$quoted})") as $row) {
			$name = (string) $row['name'];
			$rawType = is_string($row['type'] ?? null) && $row['type'] !== '' ? $row['type'] : 'TEXT';
			$nullable = ((int) ($row['notnull'] ?? 0)) === 0;
			$hasDefault = array_key_exists('dflt_value', $row) && $row['dflt_value'] !== null;
			$default = $hasDefault ? $row['dflt_value'] : null;
			$pkOrder = (int) ($row['pk'] ?? 0);
			if ($pkOrder > 0) {
				$pkCols[$pkOrder] = $name;
			}

			$autoInc = $pkOrder === 1 && $hasAutoIncrement;
			$columns[$name] = new ColumnSchema(
				name: $name,
				rawType: $rawType,
				nullable: $nullable && $pkOrder === 0,
				hasDefault: $hasDefault,
				default: $default,
				autoIncrement: $autoInc,
			);
		}
		ksort($pkCols);
		$primaryKey = array_values($pkCols);

		$indexes = [];
		foreach ($connection->fetchAll("PRAGMA index_list({$quoted})") as $idxRow) {
			$origin = (string) ($idxRow['origin'] ?? '');
			if ($origin === 'pk') {
				continue;
			}
			$idxName = (string) $idxRow['name'];
			$unique = ((int) ($idxRow['unique'] ?? 0)) === 1;
			$quotedIdx = '"' . str_replace('"', '""', $idxName) . '"';
			$idxCols = [];
			foreach ($connection->fetchAll("PRAGMA index_info({$quotedIdx})") as $infoRow) {
				if (is_string($infoRow['name'] ?? null)) {
					$idxCols[] = $infoRow['name'];
				}
			}
			if ($idxCols !== []) {
				$indexes[] = new IndexSchema($idxName, $idxCols, $unique);
			}
		}

		$fkGroups = [];
		foreach ($connection->fetchAll("PRAGMA foreign_key_list({$quoted})") as $fkRow) {
			$id = (int) $fkRow['id'];
			$seq = (int) $fkRow['seq'];
			$fkGroups[$id]['table'] = (string) $fkRow['table'];
			$fkGroups[$id]['from'][$seq] = (string) $fkRow['from'];
			$fkGroups[$id]['to'][$seq] = (string) $fkRow['to'];
			$fkGroups[$id]['on_delete'] = (string) ($fkRow['on_delete'] ?? 'NO ACTION');
			$fkGroups[$id]['on_update'] = (string) ($fkRow['on_update'] ?? 'NO ACTION');
		}

		$foreignKeys = [];
		foreach ($fkGroups as $group) {
			ksort($group['from']);
			ksort($group['to']);
			$fromCols = array_values($group['from']);
			$toCols = array_values($group['to']);
			$fkName = $this->extractConstraintName($createSql, $fromCols)
				?? SchemaNaming::foreignKeyName($qualifiedTable, $fromCols);
			$foreignKeys[] = new ForeignKeySchema(
				name: $fkName,
				columns: $fromCols,
				referencedTable: $group['table'],
				referencedColumns: $toCols,
				onDelete: ForeignKeyAction::tryFrom(strtoupper($group['on_delete'])) ?? ForeignKeyAction::NO_ACTION,
				onUpdate: ForeignKeyAction::tryFrom(strtoupper($group['on_update'])) ?? ForeignKeyAction::NO_ACTION,
			);
		}

		return new TableSchema(
			name: $qualifiedTable,
			columns: $columns,
			primaryKey: $primaryKey,
			indexes: $indexes,
			foreignKeys: $foreignKeys,
		);
	}

	/**
	 * @param non-empty-list<string> $columns
	 */
	private function extractConstraintName(string $createSql, array $columns): ?string
	{
		$colPattern = implode('\s*,\s*', array_map(
			static fn (string $c): string => '["`\[]?' . preg_quote($c, '/') . '["`\]]?',
			$columns,
		));

		if (preg_match('/CONSTRAINT\s+["`\[]?([^"`\]\s]+)["`\]]?\s+FOREIGN\s+KEY\s*\(\s*' . $colPattern . '\s*\)/i', $createSql, $m) === 1) {
			return $m[1];
		}

		return null;
	}
}
