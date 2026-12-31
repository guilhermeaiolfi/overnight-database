<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use InvalidArgumentException;
use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\ReadbackConditionException;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Pdo\PdoConnection;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\TupleExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\SelectBuilder;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\UpdateReadback;
use ON\Database\Query\Write\WriteOperation;
use ON\Database\Query\Write\WriteReadback;
use ON\Database\Query\Write\WriteResult;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Sql\Dialect\Capability;
use ON\Database\Sql\Dialect\DialectInterface;

/** @internal Set-based UPDATE readback and locked DELETE preimages. */
final readonly class ReturningExecutor
{
	private const MYSQL_PARAMETER_LIMIT = 65535;
	private const READ_BATCH_PARAMETERS = 900;

	/** @param non-empty-list<string> $key */
	public function __construct(
		private ConnectionInterface $connection,
		private DialectInterface $dialect,
		private SqlWriteExecutor $executor,
		private array $key,
		private ?UpdateReadback $request = null,
	) {
	}

	public function execute(PersistenceCommand $command): WriteResult
	{
		$family = $this->dialect->family();
		$key = $this->key;
		$assigned = array_keys($command->values);
		if ($family !== DatabaseFamily::PostgreSQL) {
			$key = array_map('strtolower', $key);
			$assigned = array_map('strtolower', $assigned);
		}
		if (count(array_unique($key)) !== count($key)) {
			throw new InvalidArgumentException('Readback key columns must be distinct.');
		}
		// SQLite aliases can update an INTEGER PRIMARY KEY under another spelling.
		if ($family === DatabaseFamily::Sqlite && array_intersect($assigned, ['rowid', '_rowid_', 'oid']) !== []) {
			throw new UnsafeWriteException('An UPDATE with readback cannot assign to a possible SQLite rowid alias.');
		}
		if (array_intersect($key, $assigned) !== []) {
			throw new UnsafeWriteException('An UPDATE with readback cannot assign to a key column.');
		}

		// A failed verification must also undo the write when the caller catches it inside a transaction.
		return $this->connection->transaction(function () use ($command): WriteResult {
			if ($this->dialect->getWriteReadback() === WriteReadback::Locked) {
				return $this->lockedWrite($command);
			}
			if ($command->operation !== WriteOperation::UPDATE || ! $this->dialect->supports(Capability::UpdateReturning)) {
				throw new UnsupportedOperationException('Cannot capture affected keys on this dialect.');
			}

			$write = $this->executor->executeStatement(PersistenceCommand::update(
				$command->table, $command->values, $command->conditions, $command->all, $this->key,
			));

			return $this->readBack($command, $this->uniqueTuples($this->key, $write->rows), $write->affectedRows);
		});
	}

	private function lockedWrite(PersistenceCommand $command): WriteResult
	{
		$delete = $command->operation === WriteOperation::DELETE;
		$name = SchemaNaming::qualifyTable($command->table, $this->connection->tablePrefix());
		$repeatable = new RepeatableUpdateFilter(SchemaNaming::tableName($name), $command->operation->name);
		$all = in_array('*', $command->returning, true);
		$projection = $all ? ['*'] : array_values(array_unique([...$command->returning, ...$this->key]));
		$before = new SelectBuilder($this->connection, $this->dialect, $command->table, columns: $delete ? $projection : $this->key);
		foreach ($command->conditions as $item) {
			$repeatable->validate($item->getCondition());
			$before->conditions()->addItem($item);
		}
		foreach ($command->values as $value) {
			if ($value instanceof ValueExpressionInterface) {
				$repeatable->validateExpression($value);
			}
		}

		// Validate the original filter before adding the key restriction.
		$original = $this->executor->compile($delete
			? PersistenceCommand::delete($command->table, $command->conditions, $command->all)
			: PersistenceCommand::update($command->table, $command->values, $command->conditions, $command->all));
		$available = self::MYSQL_PARAMETER_LIMIT - count($original->parameters());
		if ($available < 0) {
			throw new UnsupportedOperationException('Original write exceeds the MySQL parameter limit.');
		}
		$keys = $before->orderBy(...$this->key)->fetchAllForUpdate();
		if ($keys === []) {
			return new WriteResult(0, matchedRows: 0);
		}

		// Under READ COMMITTED new matches may appear after the locking SELECT.
		$tuples = $this->uniqueTuples($this->key, $keys);
		$apply = function (ConditionInterface $restriction) use ($command, $delete): WriteResult {
			$guard = $command->conditions->cloneList();
			$guard->add($restriction);

			return $this->executor->executeStatement($delete
				? PersistenceCommand::delete($command->table, $guard)
				: PersistenceCommand::update($command->table, $command->values, $guard));
		};
		$write = count($tuples) <= intdiv($available, count($this->key))
			? $apply($this->restrictTo($this->key, $tuples))
			: $this->stagedWrite($name, $tuples, $apply);

		$reportsMatches = $this->connection instanceof PdoConnection && $this->connection->updateReportsMatchedRows();
		if ($write->affectedRows < 0 || $write->affectedRows > count($keys)
			|| (($delete || $reportsMatches) && $write->affectedRows !== count($keys))
		) {
			throw new UnsafeWriteException('Unexpected affected row count for locked write.');
		}
		if ($delete) {
			$visible = array_flip($command->returning);
			$rows = [];
			foreach ($keys as $row) {
				if (! $all && array_diff_key($visible, $row) !== []) {
					throw new UnsafeWriteException('DELETE readback is missing requested columns.');
				}
				$rows[] = $all ? $row : array_intersect_key($row, $visible);
			}

			return new WriteResult(count($rows), rows: $rows, matchedRows: count($rows));
		}

		return $this->readBack($command, $tuples, $write->affectedRows);
	}

	/**
	 * @param array<string, list<int|string>> $tuples
	 * @param callable(ConditionInterface): WriteResult $apply
	 */
	private function stagedWrite(string $name, array $tuples, callable $apply): WriteResult
	{
		if ($this->dialect->family() !== DatabaseFamily::MySQL) {
			throw new UnsupportedOperationException('Too many parameters for one guarded MariaDB write.');
		}
		$stage = $this->dialect->quoteIdentifier('on_keys_' . bin2hex(random_bytes(12)));
		$table = $this->dialect->quoteQualified(...explode('.', $name));
		$columns = implode(', ', array_map($this->dialect->quoteIdentifier(...), $this->key));
		// Inherit key types and collations. Only TEMPORARY DDL avoids implicit commit.
		$this->connection->execute("CREATE TEMPORARY TABLE $stage (PRIMARY KEY ($columns)) ENGINE=InnoDB AS SELECT $columns FROM $table WHERE 0");
		try {
			$group = '(' . implode(', ', array_fill(0, count($this->key), '?')) . ')';
			foreach (array_chunk($tuples, max(1, intdiv(self::READ_BATCH_PARAMETERS, count($this->key)))) as $batch) {
				$values = implode(', ', array_fill(0, count($batch), $group));
				$count = $this->connection->execute("INSERT INTO $stage ($columns) VALUES $values", array_merge(...$batch));
				if ($count !== count($batch)) {
					throw new UnsafeWriteException('Incomplete staged key set.');
				}
			}

			return $apply(Expr::rawCondition("($columns) IN (SELECT $columns FROM $stage)"));
		} finally {
			// Temporary tables survive rollback to savepoint.
			$this->connection->execute("DROP TEMPORARY TABLE $stage");
		}
	}

	/** @param array<string, list<int|string>> $keys */
	private function readBack(PersistenceCommand $command, array $keys, int $affected): WriteResult
	{
		$columns = $command->returning;
		$visible = array_flip($columns);
		$all = in_array('*', $columns, true);
		$projection = $all ? ['*'] : array_values(array_unique([...$columns, ...$this->key]));
		$base = new SelectBuilder($this->connection, $this->dialect, $command->table, columns: $projection);
		$conditions = $keys === [] ? null : $this->request?->postconditions();
		$budget = self::READ_BATCH_PARAMETERS;
		if ($conditions !== null) {
			foreach ($conditions as $item) {
				$base->conditions()->addItem($item);
			}
			// Keep the usual batch size unless the guard competes for MySQL placeholders.
			$parameters = count($base->toSql()->parameters());
			$budget = $this->dialect->family()->is(DatabaseFamily::MySQL, DatabaseFamily::MariaDB)
				? min($budget, self::MYSQL_PARAMETER_LIMIT - $parameters)
				: max(count($this->key), $budget - $parameters);
			if ($budget < count($this->key)) {
				throw new UnsupportedOperationException('No parameter space for guarded readback keys.');
			}
		}
		$batchSize = max(1, intdiv($budget, count($this->key)));
		$rows = [];
		foreach (array_chunk($keys, $batchSize, true) as $expected) {
			$query = $base->copy()->where($this->restrictTo($this->key, $expected));
			$stored = $this->dialect->getWriteReadback()->fetch($query);
			foreach ($stored as $row) {
				$token = serialize($this->tuple($this->key, $row));
				if (! isset($expected[$token])) {
					throw new UnsafeWriteException('UPDATE readback returned an unexpected or duplicate key.');
				}
				unset($expected[$token]);
				if (! $all && array_diff_key($visible, $row) !== []) {
					throw new UnsafeWriteException('UPDATE readback is missing requested columns.');
				}
				$rows[] = $all ? $row : array_intersect_key($row, $visible);
			}
			if ($expected !== []) {
				if ($conditions !== null) {
					$this->checkMissingKeys($command, $expected);
				}
				throw new UnsafeWriteException('UPDATE readback could not confirm every key.');
			}
		}

		return new WriteResult($affected, rows: $rows, matchedRows: count($keys));
	}

	/** @param array<string, list<int|string>> $missing */
	private function checkMissingKeys(PersistenceCommand $command, array $missing): void
	{
		// Probe identities only on failure. Never expose the rejected projection.
		$query = (new SelectBuilder($this->connection, $this->dialect, $command->table, columns: $this->key))
			->where($this->restrictTo($this->key, $missing));
		$rows = $this->dialect->getWriteReadback()->fetch($query);
		$present = $this->uniqueTuples($this->key, $rows);
		if (count($present) === count($missing) && array_diff_key($missing, $present) === []) {
			throw new ReadbackConditionException('Stored rows failed the UPDATE readback conditions.');
		}
	}

	/**
	 * @param non-empty-list<string> $columns
	 * @param list<array<string, mixed>> $rows
	 * @return array<string, list<int|string>>
	 */
	private function uniqueTuples(array $columns, array $rows): array
	{
		$tuples = [];
		foreach ($rows as $row) {
			$tuple = $this->tuple($columns, $row);
			$token = serialize($tuple);
			if (isset($tuples[$token])) {
				throw new UnsafeWriteException('Readback requires a unique key.');
			}
			$tuples[$token] = $tuple;
		}

		return $tuples;
	}

	/**
	 * @param non-empty-list<string> $columns
	 * @param array<string, mixed> $row
	 * @return list<int|string>
	 */
	private function tuple(array $columns, array $row): array
	{
		$tuple = [];
		foreach ($columns as $column) {
			$value = $row[$column] ?? null;
			if (! is_int($value) && ! is_string($value)) {
				throw new UnsafeWriteException('Readback keys must contain non-null integer or string values.');
			}
			$tuple[] = $value;
		}

		return $tuple;
	}

	/**
	 * @param non-empty-list<string> $columns
	 * @param array<string, list<int|string>> $tuples
	 */
	private function restrictTo(array $columns, array $tuples): ConditionInterface
	{
		if (count($columns) === 1) {
			return Expr::column($columns[0])->in(array_column($tuples, 0));
		}

		$fields = array_map(Expr::column(...), $columns);
		if ($this->dialect->family() !== DatabaseFamily::SqlServer) {
			$values = [];
			foreach ($tuples as $tuple) {
				$values[] = new TupleExpr(array_map(Expr::literal(...), $tuple));
			}

			return (new TupleExpr($fields))->in($values);
		}

		$matches = [];
		foreach ($tuples as $tuple) {
			$parts = [];
			foreach ($fields as $i => $field) {
				$parts[] = $field->eq($tuple[$i]);
			}
			$matches[] = Expr::and(...$parts);
		}

		return Expr::or(...$matches);
	}
}
