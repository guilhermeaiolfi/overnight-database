<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use InvalidArgumentException;
use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Pdo\PdoConnection;
use ON\Database\Query\Condition\ConditionItem;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\SelectBuilder;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteOperation;
use ON\Database\Query\Write\WriteResult;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Sql\Dialect\DialectFactory;
use ON\Database\Sql\Dialect\DialectInterface;

/**
 * Single concrete write executor for INSERT, UPDATE, and DELETE commands.
 */
final readonly class SqlWriteExecutor
{
	private SqlWriteCompiler $compiler;
	private DialectInterface $dialect;

	public function __construct(
		private ConnectionInterface $connection,
		?DialectInterface $dialect = null,
	) {
		$this->dialect = $dialect ?? DialectFactory::forConnection($connection);
		$this->compiler = new SqlWriteCompiler($this->dialect, $connection->tablePrefix());
	}

	/** @param list<list<string>> $uniqueKeys */
	public function executeInsert(
		PersistenceCommand $command,
		array $uniqueKeys,
		bool $autoIncrement = false,
		?string $sequence = null,
	): WriteResult {
		if ($command->operation !== WriteOperation::INSERT) {
			throw new InvalidArgumentException('An individual INSERT requires an INSERT command.');
		}
		if ($command->returning === []) {
			return $this->execute($this->insertCommand($command, [], null));
		}

		$returning = in_array('*', $command->returning, true) ? ['*'] : array_values(array_unique($command->returning));
		$identityColumn = $this->missingInsertIdentity($command);
		$idOnly = $identityColumn !== null && $returning === [$identityColumn];
		if ($identityColumn !== null) {
			array_unshift($uniqueKeys, [$identityColumn]);
		}
		foreach ($uniqueKeys as $columns) {
			if ($columns === [] || in_array('', array_map('trim', $columns), true)) {
				throw new InvalidArgumentException('INSERT unique keys must contain physical column names.');
			}
		}

		$knownKey = $this->findInsertKey($uniqueKeys, $command->values);
		// SQL Server rejects OUTPUT without INTO on tables with enabled INSERT triggers.
		$native = $this->dialect->supportsInsertReturning()
			&& (! $this->dialect->usesOutputClause() || ($knownKey === [] && ! ($autoIncrement && $identityColumn !== null)));
		$canUseLastId = $identityColumn !== null && ($autoIncrement || $sequence !== null);
		if ($uniqueKeys === [] || (! $native && $knownKey === [] && ! $canUseLastId)) {
			throw new UnsupportedOperationException('INSERT RETURNING requires a stable unique key for readback.');
		}

		$nativeColumns = $native ? array_values(array_unique(array_merge(...$uniqueKeys))) : [];
		$insert = $this->insertCommand(
			$command,
			$native && $idOnly ? $returning : $nativeColumns,
			($native && $idOnly) || (! $native && $canUseLastId) ? $identityColumn : null,
		);

		return $this->connection->transaction(function () use ($insert, $uniqueKeys, $native, $returning, $identityColumn, $idOnly, $sequence): WriteResult {
			$write = $this->executeCommand($insert, $sequence);
			if ($write->affectedRows === 0) {
				return $write;
			}
			$this->requireAtMostOneRow($write->affectedRows, 'An INSERT');

			if ($idOnly && $write->generatedId !== null) {
				return new WriteResult(1, $write->generatedId, [[$identityColumn => $write->generatedId]]);
			}

			$values = $native ? ($write->firstRow() ?? []) : $insert->values;
			if ($identityColumn !== null && $write->generatedId !== null) {
				$values[$identityColumn] = $write->generatedId;
			}
			$key = $this->findInsertKey($uniqueKeys, $values);
			if ($key === []) {
				throw new UnsupportedOperationException('INSERT RETURNING requires a stable unique key for readback.');
			}

			$select = $this->selectByKey($insert->table, $returning, $this->keyConditions($insert->table, $key));
			if ($this->dialect->family() !== DatabaseFamily::SqlServer) {
				$select->limit(2);
			}
			$rows = $this->dialect->family()->isMySqlFamily() ? $select->fetchAllForUpdate() : $select->fetchAll();
			if (count($rows) !== 1) {
				throw new UnsafeWriteException('INSERT RETURNING could not re-read exactly one row by its unique key.');
			}
			$identity = $identityColumn === null ? null : ($rows[0][$identityColumn] ?? null);
			if ($identityColumn !== null && ! is_int($identity) && ! is_string($identity)) {
				throw new UnsafeWriteException('INSERT RETURNING could not retrieve the generated primary key.');
			}

			return new WriteResult(1, $identity, $rows);
		});
	}

	public function compile(PersistenceCommand $command): SqlFragment
	{
		return $this->compiler->compile($command);
	}

	public function execute(PersistenceCommand $command): WriteResult
	{
		return $this->executeCommand($command);
	}

	private function executeCommand(PersistenceCommand $command, ?string $sequence = null): WriteResult
	{
		$fragment = $this->compiler->compile($command);

		if ($command->returning !== []) {
			$rows = $this->connection->fetchAll($fragment->sql(), $fragment->parameters());
			$identity = $command->generatedIdColumn !== null
				? ($rows[0][$command->generatedIdColumn] ?? null)
				: null;

			return new WriteResult(
				affectedRows: count($rows),
				generatedId: is_int($identity) || is_string($identity) ? $identity : null,
				rows: $rows,
			);
		}

		$affected = $this->connection->execute($fragment->sql(), $fragment->parameters());
		$generatedId = null;

		if ($command->operation === WriteOperation::INSERT && $command->generatedIdColumn !== null && $affected > 0) {
			$lastId = $this->connection->lastInsertId($sequence);
			if ($lastId !== false && $lastId !== '' && ($lastId !== '0' || $this->dialect->family() === DatabaseFamily::Sqlite)) {
				$generatedId = ctype_digit($lastId) && (string) (int) $lastId === $lastId ? (int) $lastId : $lastId;
			}
		}

		return new WriteResult(
			affectedRows: $affected,
			generatedId: $generatedId,
			rows: [],
		);
	}

	/** @param array<array-key, mixed> $key */
	public function executeUpdateByKey(
		PersistenceCommand $command,
		array $key,
		?ConditionList $postConditions = null,
	): WriteResult {
		if ($command->operation !== WriteOperation::UPDATE || $key === []) {
			throw new InvalidArgumentException('An UPDATE by key requires an UPDATE command and a non-empty key.');
		}
		if ($command->returning === [] && $postConditions !== null && ! $postConditions->isEmpty()) {
			throw new InvalidArgumentException('UPDATE by key postconditions require at least one returning column.');
		}
		if ($this->connection->isInTransaction() !== true) {
			throw new UnsupportedOperationException('An UPDATE by key requires an active transaction.');
		}

		$family = $this->dialect->family();
		$keyConditions = $this->keyConditions($command->table, $key);
		$columns = array_keys($key);

		foreach (array_keys($command->values) as $column) {
			foreach ($columns as $keyColumn) {
				if ($this->sameColumn($column, $keyColumn)) {
					throw new UnsafeWriteException('An UPDATE by key cannot assign to a key column.');
				}
			}
		}

		$guard = $this->combineWithKey($command->conditions, $keyConditions);
		$mysql = $family->isMySqlFamily();
		$readBeforeUpdate = $mysql && ! ($this->connection instanceof PdoConnection && $this->connection->updateReportsMatchedRows());
		if ($readBeforeUpdate) {
			$this->validateRepeatableFilters($command);
		}

		$update = $this->compile(PersistenceCommand::update($command->table, $command->values, $guard));
		if ($readBeforeUpdate) {
			$before = $this->selectByKey($command->table, $columns, $guard)->limit(2)->fetchAllForUpdate();
			$this->requireAtMostOneRow(count($before), 'An UPDATE by key');
			if ($before === []) {
				return new WriteResult(0, matchedRows: 0);
			}
		}

		$affected = $this->connection->execute($update->sql(), $update->parameters());
		$this->requireAtMostOneRow($affected, 'An UPDATE by key');
		$matched = $readBeforeUpdate ? 1 : $affected;
		$rows = [];
		if ($matched === 1 && $command->returning !== []) {
			$after = $this->selectByKey(
				$command->table,
				$command->returning,
				$this->combineWithKey($postConditions, $keyConditions),
			);
			if ($family !== DatabaseFamily::SqlServer) {
				$after->limit(2);
			}
			$rows = $mysql ? $after->fetchAllForUpdate() : $after->fetchAll();
			$this->requireAtMostOneRow(count($rows), 'An UPDATE by key');
		}

		return new WriteResult($affected, rows: $rows, matchedRows: $matched);
	}

	/** @param array<array-key, mixed> $key */
	public function executeDeleteByKey(PersistenceCommand $command, array $key): WriteResult
	{
		if ($command->operation !== WriteOperation::DELETE || $key === [] || $command->returning === []) {
			throw new InvalidArgumentException('A DELETE by key requires a DELETE command, a non-empty key and a returning projection.');
		}

		$family = $this->dialect->family();
		$native = $this->dialect->supportsDeleteReturning();
		if (! $native) {
			if (! $family->isMySqlFamily() && $family !== DatabaseFamily::PostgreSQL) {
				throw new UnsupportedOperationException('DELETE by key requires DELETE RETURNING or SELECT FOR UPDATE.');
			}
			$this->validateRepeatableFilters($command);
		}

		$guard = $this->combineWithKey($command->conditions, $this->keyConditions($command->table, $key));
		$projection = in_array('*', $command->returning, true) ? ['*'] : $command->returning;
		$delete = PersistenceCommand::delete($command->table, $guard, returning: $native ? $projection : []);

		return $this->connection->transaction(function () use ($delete, $guard, $native, $projection): WriteResult {
			$before = [];
			if (! $native) {
				$before = $this->selectByKey($delete->table, $projection, $guard)->limit(2)->fetchAllForUpdate();
				$this->requireAtMostOneRow(count($before), 'A DELETE by key');
				if ($before === []) {
					return new WriteResult(0, matchedRows: 0);
				}
			}

			$write = $this->execute($delete);
			$this->requireAtMostOneRow($write->affectedRows, 'A DELETE by key');
			$rows = $write->affectedRows === 1 ? ($native ? $write->rows : $before) : [];
			if ($rows !== [] && $projection !== ['*'] && array_diff($projection, array_keys($rows[0])) !== []) {
				throw new UnsafeWriteException('DELETE RETURNING did not return the requested physical columns.');
			}

			return new WriteResult($write->affectedRows, rows: $rows, matchedRows: $write->affectedRows);
		});
	}

	/** @param list<string> $returning */
	private function insertCommand(PersistenceCommand $command, array $returning, ?string $identityColumn): PersistenceCommand
	{
		return $command->values === []
			? PersistenceCommand::insertDefaults($command->table, $returning, $identityColumn)
			: PersistenceCommand::insert($command->table, $command->values, $returning, $command->conflictColumns, $identityColumn);
	}

	private function missingInsertIdentity(PersistenceCommand $command): ?string
	{
		$identity = $command->generatedIdColumn;
		if ($identity === null || (! in_array($identity, $command->returning, true) && ! in_array('*', $command->returning, true))) {
			return null;
		}
		foreach ($command->values as $column => $value) {
			if ($value !== null && $this->sameColumn($column, $identity)) {
				return null;
			}
		}

		return $identity;
	}

	private function sameColumn(string $first, string $second): bool
	{
		return $first === $second || ($this->dialect->family() !== DatabaseFamily::PostgreSQL && strcasecmp($first, $second) === 0);
	}

	/**
	 * @param list<list<string>> $uniqueKeys
	 * @param array<string, mixed> $values
	 * @return array<string, bool|float|int|string>
	 */
	private function findInsertKey(array $uniqueKeys, array $values): array
	{
		foreach ($uniqueKeys as $columns) {
			$key = [];
			foreach ($columns as $column) {
				$value = $values[$column] ?? null;
				if (! is_scalar($value) || (is_float($value) && ! is_finite($value))) {
					continue 2;
				}
				$key[$column] = $value;
			}

			return $key;
		}

		return [];
	}

	/** @param array<array-key, mixed> $key */
	private function keyConditions(string $table, array $key): ConditionList
	{
		$sqliteTable = $this->dialect->family() === DatabaseFamily::Sqlite
			? SchemaNaming::tableName(SchemaNaming::qualifyTable($table, $this->connection->tablePrefix()))
			: null;
		$conditions = new ConditionList();
		foreach ($key as $column => $value) {
			if (! is_string($column) || trim($column) === '' || ! is_scalar($value)) {
				throw new InvalidArgumentException('The key must map physical columns to non-null scalar values.');
			}
			// An unknown unqualified identifier can be interpreted as a string by SQLite.
			$field = $sqliteTable === null ? Expr::column($column) : Expr::raw($this->dialect->quoteQualified($sqliteTable, $column));
			$conditions->add($field->eq($value));
		}

		return $conditions;
	}

	private function validateRepeatableFilters(PersistenceCommand $command): void
	{
		$table = SchemaNaming::qualifyTable($command->table, $this->connection->tablePrefix());
		$filter = new RepeatableUpdateFilter(SchemaNaming::tableName($table), $command->operation->name);
		foreach ($command->conditions->getAll() as $condition) {
			$filter->validate($condition);
		}
	}

	private function combineWithKey(?ConditionList $filters, ConditionList $key): ConditionList
	{
		$combined = new ConditionList();
		foreach ($filters ?? [] as $item) {
			$condition = $item->getCondition();
			// Group each filter so that even a raw OR cannot escape the key predicate.
			$combined->addItem(new ConditionItem(
				$condition instanceof LogicalCondition ? $condition : Expr::and($condition),
				$item->getTagSet(),
				$item->getMeta(),
			));
		}
		foreach ($key as $item) {
			$combined->addItem($item);
		}

		return $combined;
	}

	/** @param list<string> $columns */
	private function selectByKey(string $table, array $columns, ConditionList $conditions): SelectBuilder
	{
		$query = new SelectBuilder($this->connection, $this->dialect, $table, columns: $columns);
		foreach ($conditions as $item) {
			$query->conditions()->addItem($item);
		}

		return $query;
	}

	private function requireAtMostOneRow(int $count, string $operation): void
	{
		if ($count > 1) {
			throw new UnsafeWriteException("{$operation} matched more than one row.");
		}
		if ($count < 0) {
			throw new UnsupportedOperationException("{$operation} requires a reliable affected row count.");
		}
	}
}
