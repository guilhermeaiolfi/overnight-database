<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Write\WriteIdentity;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Sql\Dialect\Capability;
use ON\Database\Sql\Dialect\DialectInterface;

/** @internal Discover physical keys once per database, loading alternate indexes only on demand. */
final class WriteIdentityResolver
{
	/** @var array<string, WriteIdentity|null> */
	private array $primary = [];

	/** @var array<string, list<WriteIdentity>> */
	private array $alternates = [];

	public function __construct(private readonly ConnectionInterface $connection, private readonly DialectInterface $dialect)
	{
	}

	public function clear(): void
	{
		$this->primary = $this->alternates = [];
	}

	public function primary(string $table): ?WriteIdentity
	{
		if (! array_key_exists($table, $this->primary)) {
			$this->primary[$table] = $this->readPrimary($table);
		}

		return $this->primary[$table];
	}

	private function readPrimary(string $table): ?WriteIdentity
	{
		$name = SchemaNaming::qualifyTable($table, $this->connection->tablePrefix());
		$parts = explode('.', $name);
		$quoted = $this->dialect->quoteQualified(...$parts);
		$family = $this->dialect->family();
		$auto = false;
		if (count($parts) > 2) {
			throw new UnsupportedOperationException('Cross-catalog identity lookup is unsupported.');
		}

		if ($family === DatabaseFamily::Sqlite) {
			$prefix = count($parts) === 2 ? $this->dialect->quoteIdentifier($parts[0]) . '.' : '';
			$target = $this->dialect->quoteIdentifier(SchemaNaming::tableName($name));
			$keys = [];
			foreach ($this->connection->fetchAll("PRAGMA {$prefix}table_info({$target})") as $row) {
				if ((int) $row['pk'] > 0) {
					$keys[(int) $row['pk']] = $row;
				}
			}
			ksort($keys);
			$columns = array_column($keys, 'name');
			if (! $this->dialect->supports(Capability::InsertReturning) && count($keys) === 1
				&& strtoupper($keys[1]['type']) === 'INTEGER'
			) {
				// WITHOUT ROWID and INTEGER PRIMARY KEY DESC have a separate PK index.
				$indexes = $this->connection->fetchAll("PRAGMA {$prefix}index_list({$target})");
				$auto = ! in_array('pk', array_column($indexes, 'origin'), true);
			}
		} elseif ($family->is(DatabaseFamily::MySQL, DatabaseFamily::MariaDB)) {
			$rows = $this->connection->fetchAll(
				"SELECT c.COLUMN_NAME AS key_name, c.EXTRA AS extra, t.ENGINE AS engine
				 FROM information_schema.KEY_COLUMN_USAGE k
				 JOIN information_schema.COLUMNS c USING(TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME)
				 JOIN information_schema.TABLES t USING(TABLE_SCHEMA, TABLE_NAME)
				 WHERE k.TABLE_SCHEMA = COALESCE(?, DATABASE()) AND k.TABLE_NAME = ?
				   AND k.CONSTRAINT_NAME = 'PRIMARY' ORDER BY k.ORDINAL_POSITION",
				[count($parts) === 2 ? $parts[0] : null, SchemaNaming::tableName($name)],
			);
			if ($rows !== [] && strcasecmp($rows[0]['engine'], 'InnoDB') !== 0) {
				throw new UnsupportedOperationException('Locked RETURNING requires an InnoDB table.');
			}
			$columns = array_column($rows, 'key_name');
			$auto = count($rows) === 1 && str_contains($rows[0]['extra'], 'auto_increment');
		} elseif ($family === DatabaseFamily::PostgreSQL) {
			$columns = array_column($this->connection->fetchAll(
				"SELECT a.attname FROM pg_catalog.pg_constraint c
				 CROSS JOIN LATERAL unnest(c.conkey) WITH ORDINALITY AS k(num, pos)
				 JOIN pg_catalog.pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.num
				 WHERE c.conrelid = CAST(? AS regclass) AND c.contype = 'p' ORDER BY k.pos",
				[$quoted],
			), 'attname');
		} elseif ($family === DatabaseFamily::SqlServer) {
			$columns = array_column($this->connection->fetchAll(
				'SELECT c.name FROM sys.indexes i
				 JOIN sys.index_columns k ON k.object_id = i.object_id AND k.index_id = i.index_id
				 JOIN sys.columns c ON c.object_id = k.object_id AND c.column_id = k.column_id
				 WHERE i.object_id = OBJECT_ID(?) AND i.is_primary_key = 1 AND k.key_ordinal > 0
				 ORDER BY k.key_ordinal',
				[$quoted],
			), 'name');
		} else {
			$columns = [];
		}

		return $columns === [] ? null : new WriteIdentity($columns, $auto);
	}

	/** @param array<string, mixed> $values */
	public function alternate(string $table, array $values): ?WriteIdentity
	{
		$indexes = $this->alternates[$table] ??= $this->readAlternates($table);
		foreach ($indexes as $identity) {
			if ($identity->getValues($values, $this->dialect) !== null) {
				return $identity;
			}
		}

		return null;
	}

	/** @return list<WriteIdentity> */
	private function readAlternates(string $table): array
	{
		$name = SchemaNaming::qualifyTable($table, $this->connection->tablePrefix());
		$parts = explode('.', $name);
		$target = SchemaNaming::tableName($name);
		$schema = count($parts) === 2 ? $parts[0] : null;
		$family = $this->dialect->family();
		$indexes = [];
		if ($family === DatabaseFamily::Sqlite) {
			$prefix = $schema === null ? '' : $this->dialect->quoteIdentifier($schema) . '.';
			$quoted = $this->dialect->quoteIdentifier($target);
			foreach ($this->connection->fetchAll("PRAGMA {$prefix}index_list({$quoted})") as $index) {
				if (! $index['unique'] || $index['partial'] || $index['origin'] === 'pk') {
					continue;
				}
				$key = $this->dialect->quoteIdentifier($index['name']);
				$indexes[] = array_column($this->connection->fetchAll("PRAGMA {$prefix}index_info({$key})"), 'name');
			}
		} else {
			$quoted = $this->dialect->quoteQualified(...$parts);
			$rows = match ($family) {
				DatabaseFamily::MySQL, DatabaseFamily::MariaDB => $this->connection->fetchAll(
					"SELECT s.INDEX_NAME AS idx, s.COLUMN_NAME AS col
					 FROM information_schema.STATISTICS s JOIN information_schema.TABLES t USING(TABLE_SCHEMA, TABLE_NAME)
					 WHERE s.TABLE_SCHEMA = COALESCE(?, DATABASE()) AND s.TABLE_NAME = ? AND t.ENGINE = 'InnoDB'
					   AND s.NON_UNIQUE = 0 AND s.INDEX_NAME <> 'PRIMARY' ORDER BY s.INDEX_NAME, s.SEQ_IN_INDEX",
					[$schema, $target],
				),
				DatabaseFamily::PostgreSQL => $this->connection->fetchAll(
					'SELECT i.indexrelid AS idx, a.attname AS col FROM pg_catalog.pg_index i
					 CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(num, pos)
					 JOIN pg_catalog.pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.num
					 WHERE i.indrelid = CAST(? AS regclass) AND i.indisunique AND NOT i.indisprimary AND i.indisvalid
					   AND i.indpred IS NULL AND i.indexprs IS NULL AND k.pos <= i.indnkeyatts ORDER BY idx, k.pos',
					[$quoted],
				),
				DatabaseFamily::SqlServer => $this->connection->fetchAll(
					'SELECT i.index_id AS idx, c.name AS col FROM sys.indexes i
					 JOIN sys.index_columns k ON k.object_id = i.object_id AND k.index_id = i.index_id
					 JOIN sys.columns c ON c.object_id = k.object_id AND c.column_id = k.column_id
					 WHERE i.object_id = OBJECT_ID(?) AND i.is_unique = 1 AND i.is_primary_key = 0
					   AND i.has_filter = 0 AND i.is_disabled = 0 AND k.key_ordinal > 0 ORDER BY idx, k.key_ordinal',
					[$quoted],
				),
				default => [],
			};
			foreach ($rows as $row) {
				$indexes[$row['idx']][] = $row['col'];
			}
		}

		$keys = [];
		foreach ($indexes as $columns) {
			// An expression component cannot be recovered from submitted column values.
			if ($columns !== [] && ! in_array(null, $columns, true)) {
				$keys[] = new WriteIdentity($columns);
			}
		}

		return $keys;
	}
}
