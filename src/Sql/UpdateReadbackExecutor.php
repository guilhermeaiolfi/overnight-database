<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use InvalidArgumentException;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\ReadbackConditionException;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Pdo\PdoConnection;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\TupleExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\UpdateReadback;
use ON\Database\Query\Write\WriteResult;
use ON\Database\Schema\SchemaNaming;

/** @internal Only constructed for explicitly requested UPDATE readback. */
final readonly class UpdateReadbackExecutor
{
	private const MYSQL_PARAMETER_LIMIT = 65535;
	private const READ_BATCH_PARAMETERS = 900;

	public function __construct(private Database $database)
	{
	}

	public function execute(UpdateReadback $request): WriteResult
	{
		$command = $request->update;
		$family = $this->database->dialect()->family();
		$key = $request->key;
		$assigned = array_keys($command->values);
		if ($family !== DatabaseFamily::PostgreSQL) {
			$key = array_map('strtolower', $key);
			$assigned = array_map('strtolower', $assigned);
		}
		if (count(array_unique($key)) !== count($key)) {
			throw new InvalidArgumentException('Readback key columns must be distinct.');
		}
		if (array_intersect($key, $assigned) !== []) {
			throw new UnsafeWriteException('An UPDATE with readback cannot assign to a key column.');
		}

		// A failed verification must also undo the write when the caller catches it inside a transaction.
		return $this->database->transaction(function () use ($request, $family): WriteResult {
			$command = $request->update;
			if ($family->isMySqlFamily()) {
				return $this->lockedUpdate($request);
			}

			$write = $this->database->execute(PersistenceCommand::update(
				$command->table, $command->values, $command->conditions, $command->all, $request->key,
			));

			return $this->readBack($request, $this->uniqueTuples($request->key, $write->rows), $write->affectedRows, false);
		});
	}

	private function lockedUpdate(UpdateReadback $request): WriteResult
	{
		$command = $request->update;
		$table = $this->database->table($command->table);
		$repeatable = new RepeatableUpdateFilter(SchemaNaming::tableName($table->qualifiedName()));
		$before = $table->select(...$request->key);
		foreach ($command->conditions as $item) {
			$repeatable->validate($item->getCondition());
			$before->conditions()->addItem($item);
		}
		foreach ($command->values as $value) {
			if ($value instanceof ValueExpressionInterface) {
				throw new UnsupportedOperationException('Locked UPDATE readback requires bound assignment values.');
			}
		}

		// Validate the original filter before adding the key restriction. Never split the UPDATE.
		$original = $this->database->writeExecutor()->compile(PersistenceCommand::update(
			$command->table, $command->values, $command->conditions, $command->all,
		));
		$limit = intdiv(self::MYSQL_PARAMETER_LIMIT - count($original->parameters()), count($request->key));
		if ($limit < 1) {
			throw new UnsupportedOperationException('No parameter space for UPDATE readback keys.');
		}
		$keys = $before->limit($limit + 1)->fetchAllForUpdate();
		if ($keys === []) {
			return new WriteResult(0, matchedRows: 0);
		}
		if (count($keys) > $limit) {
			throw new UnsupportedOperationException('Too many keys for one guarded UPDATE.');
		}

		// Under READ COMMITTED new matches may appear after the locking SELECT.
		$tuples = $this->uniqueTuples($request->key, $keys);
		$guard = $command->conditions->cloneList();
		$guard->add($this->restrictTo($request->key, $tuples));
		$write = $this->database->execute(PersistenceCommand::update($command->table, $command->values, $guard));
		$connection = $this->database->connection();
		$reportsMatches = $connection instanceof PdoConnection && $connection->updateReportsMatchedRows();
		if ($write->affectedRows < 0 || $write->affectedRows > count($keys)
			|| ($reportsMatches && $write->affectedRows !== count($keys))
		) {
			throw new UnsafeWriteException('Unexpected affected row count for locked UPDATE.');
		}

		return $this->readBack($request, $tuples, $write->affectedRows, true);
	}

	/** @param array<string, list<int|string>> $keys */
	private function readBack(UpdateReadback $request, array $keys, int $affected, bool $lock): WriteResult
	{
		$columns = $request->update->returning;
		$visible = array_flip($columns);
		$all = in_array('*', $columns, true);
		$projection = $all ? ['*'] : array_values(array_unique([...$columns, ...$request->key]));
		$base = $this->database->table($request->update->table)->select(...$projection);
		$conditions = $keys === [] ? null : $request->postconditions();
		$budget = self::READ_BATCH_PARAMETERS;
		if ($conditions !== null) {
			foreach ($conditions as $item) {
				$base->conditions()->addItem($item);
			}
			// Keep the usual batch size unless the guard competes for MySQL placeholders.
			$parameters = count($base->toSql()->parameters());
			$budget = $lock ? min($budget, self::MYSQL_PARAMETER_LIMIT - $parameters) : max(count($request->key), $budget - $parameters);
			if ($budget < count($request->key)) {
				throw new UnsupportedOperationException('No parameter space for guarded readback keys.');
			}
		}
		$batchSize = max(1, intdiv($budget, count($request->key)));
		$rows = [];
		foreach (array_chunk($keys, $batchSize, true) as $expected) {
			$query = $base->copy()->where($this->restrictTo($request->key, $expected));
			$stored = $lock ? $query->fetchAllForUpdate() : $query->fetchAll();
			foreach ($stored as $row) {
				$token = serialize($this->tuple($request->key, $row));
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
					$this->checkMissingKeys($request, $expected, $lock);
				}
				throw new UnsafeWriteException('UPDATE readback could not confirm every key.');
			}
		}

		return new WriteResult($affected, rows: $rows, matchedRows: count($keys));
	}

	/** @param array<string, list<int|string>> $missing */
	private function checkMissingKeys(UpdateReadback $request, array $missing, bool $lock): void
	{
		// Probe identities only on failure. Never expose the rejected projection.
		$query = $this->database->table($request->update->table)->select(...$request->key)
			->where($this->restrictTo($request->key, $missing));
		$rows = $lock ? $query->fetchAllForUpdate() : $query->fetchAll();
		$present = $this->uniqueTuples($request->key, $rows);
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
				throw new UnsafeWriteException('UPDATE readback requires a unique key.');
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
		if ($this->database->dialect()->family()->isMySqlFamily()) {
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
