<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Write\WriteIdentity;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Sql\Dialect\DialectInterface;

/** @internal Fetch only the ordered primary key and generation facts needed by a projected write. */
final readonly class WriteIdentityResolver
{
	public function __construct(private ConnectionInterface $connection, private DialectInterface $dialect)
	{
	}

	public function resolve(string $table): WriteIdentity
	{
		$name = SchemaNaming::qualifyTable($table, $this->connection->tablePrefix());
		$parts = explode('.', $name);
		$quoted = $this->dialect->quoteQualified(...$parts);
		$family = $this->dialect->family();
		$auto = false;
		if (count($parts) > 2) {
			throw new UnsupportedOperationException('Supply explicit identity metadata for cross-catalog writes.');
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
			if (! $this->dialect->supportsInsertReturning() && count($keys) === 1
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

		if ($columns === []) {
			throw new UnsupportedOperationException("RETURNING requires a stable unique key for {$name}. Supply WriteIdentity or define a primary key.");
		}

		return new WriteIdentity($columns, $auto);
	}
}
