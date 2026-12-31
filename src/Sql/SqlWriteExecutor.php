<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use InvalidArgumentException;
use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UniqueConstraintViolation;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Pdo\PdoConnection;
use ON\Database\Query\Condition\ConditionItem;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\SelectBuilder;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteIdentity;
use ON\Database\Query\Write\WriteOperation;
use ON\Database\Query\Write\WriteResult;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Sql\Dialect\Capability;
use ON\Database\Sql\Dialect\DialectFactory;
use ON\Database\Sql\Dialect\DialectInterface;

/**
 * Single concrete write executor for INSERT, UPDATE, and DELETE commands.
 */
final readonly class SqlWriteExecutor
{
	private SqlWriteCompiler $compiler;
	private DialectInterface $dialect;
	private WriteIdentityResolver $identities;

	public function __construct(
		private ConnectionInterface $connection,
		?DialectInterface $dialect = null,
	) {
		$this->dialect = $dialect ?? DialectFactory::forConnection($connection);
		$this->identities = new WriteIdentityResolver($connection, $this->dialect);
		$this->compiler = new SqlWriteCompiler($this->dialect, $connection->tablePrefix());
	}

	public function clearSchemaCache(): void
	{
		$this->identities->clear();
	}

	public function insert(PersistenceCommand $command): WriteResult
	{
		if ($command->operation !== WriteOperation::INSERT) {
			throw new InvalidArgumentException('An individual INSERT requires an INSERT command.');
		}
		if ($command->returning === []) {
			return $this->executeStatement($command);
		}

		return $this->connection->transaction(fn () => $this->insertReturning($command));
	}

	/** @param list<string> $matchColumns */
	public function insertOrMatch(PersistenceCommand $command, array $matchColumns): WriteResult
	{
		if ($command->operation !== WriteOperation::INSERT || $command->conflictColumns !== null) {
			throw new InvalidArgumentException('Matching requires a strict INSERT command.');
		}
		$identity = new WriteIdentity($matchColumns);
		$required = $identity->getValues($command->values, $this->dialect);
		if ($required === null) {
			throw new InvalidArgumentException('Match columns require non-null finite scalar values.');
		}
		$family = $this->dialect->family();
		if ($family !== DatabaseFamily::Sqlite && ! $this->dialect->supports(Capability::SelectForUpdate)) {
			throw new UnsupportedOperationException('Insert matching requires transactional conflict detection and locking reads.');
		}
		$insert = function () use ($command, $identity): WriteResult {
			$write = $command->returning === []
				? $this->executeStatement($command)
				: $this->insertReturning($command, $identity);
			if ($write->affectedRows !== 1) {
				throw new UnsafeWriteException('The INSERT did not establish a row.');
			}

			return $write;
		};
		// Roll back the strict insert and any trigger effects before recovery.
		$operation = function () use ($command, $insert, $required): WriteResult {
			try {
				return $this->connection->transaction($insert);
			} catch (UniqueConstraintViolation $error) {
				return $this->existingInsert($command, $required, $error);
			}
		};

		return $this->connection->isInTransaction() === true ? $operation() : $this->connection->transaction($operation);
	}

	/** @param non-empty-array<string, scalar> $required */
	private function existingInsert(PersistenceCommand $command, array $required, UniqueConstraintViolation $error): WriteResult
	{
		$table = SchemaNaming::tableName(SchemaNaming::qualifyTable($command->table, $this->connection->tablePrefix()));
		if ($error->table !== null && ! $this->sameTable($error->table, $table)) {
			throw $error;
		}
		$lock = $this->dialect->supports(Capability::SelectForUpdate);
		// Only an exact SQLite diagnostic proves existence without a read.
		// Another unique index may have failed first, so otherwise check the requested tuple.
		if (! $lock && $command->returning === [] && $error->table !== null
			&& count($required) === count($error->columns)
			&& array_udiff(array_keys($required), $error->columns, 'strcasecmp') === []) {
			return new WriteResult(0, matchedRows: 1);
		}

		$columns = $command->returning === [] ? [array_key_first($required)] : $this->getProjection($command);
		$query = $this->selectByKey($command->table, $columns, $this->keyConditions($command->table, $required))->limit(2);
		$rows = $lock ? $query->fetchAllForUpdate() : $query->fetchAll();
		if ($rows === []) {
			throw $error;
		}
		if (count($rows) > 1 || ($command->returning !== [] && ! $this->hasColumns($rows[0], $columns))) {
			throw new UnsafeWriteException('INSERT match requires one row with every requested column.');
		}

		return new WriteResult(0, rows: $command->returning === [] ? [] : $rows, matchedRows: 1);
	}

	/** Runs inside the transaction that owns the INSERT and its verification. */
	private function insertReturning(PersistenceCommand $command, ?WriteIdentity $match = null): WriteResult
	{
		$table = $command->table;
		$values = $command->values;
		$returning = $this->getProjection($command);
		$primary = $match === null ? $this->identities->primary($table) : null;
		$identity = $match ?? $primary;
		$key = $identity?->getValues($values, $this->dialect);
		$generated = null;
		if ($key === null && $primary !== null && count($primary->columns) === 1) {
			$column = $this->dialect->findColumn($values, $primary->columns[0]);
			if ($column === null || $values[$column] === null) {
				$generated = $primary->columns[0];
			}
		}
		$lastId = $generated !== null && $primary->autoIncrement;
		// Prefer a known key on SQL Server, where triggers can prohibit OUTPUT.
		$native = $this->dialect->supports(Capability::InsertReturning) && ! ($this->dialect->usesOutputClause() && $key !== null);
		if ($identity === null || (! $native && $key === null && ! $lastId)) {
			$identity = $this->identities->alternate($table, $values)
				?? throw new UnsupportedOperationException('INSERT RETURNING requires a stable unique key for readback.');
			$key = $identity->getValues($values, $this->dialect);
			$native = false;
		}
		if (! $native && $identity->autoIncrement && $key !== null && reset($key) == 0
			&& $this->dialect->family()->is(DatabaseFamily::MySQL, DatabaseFamily::MariaDB)) {
			throw new UnsupportedOperationException('Omit the auto-increment key instead of supplying an ambiguous zero.');
		}

		$columns = $native ? $identity->columns : [];
		$insert = $values === []
			? PersistenceCommand::insertDefaults($table, $columns)
			: PersistenceCommand::insert($table, $values, $columns, $command->conflictColumns);
		$write = $this->executeStatement($insert);
		if ($write->affectedRows === 0) {
			return $write;
		}
		$this->requireAtMostOneRow($write->affectedRows, 'An INSERT');
		if ($native) {
			$key = $identity->getValues($write->firstRow() ?? [], $this->dialect);
		} elseif ($lastId) {
			$id = $this->connection->lastInsertId();
			if ($id !== false && $id !== '' && ($id !== '0' || $this->dialect->family() === DatabaseFamily::Sqlite)) {
				$key = [$generated => ctype_digit($id) && (string) (int) $id === $id ? (int) $id : $id];
			}
		}
		if ($key === null) {
			throw new UnsupportedOperationException('INSERT RETURNING requires a stable unique key for readback.');
		}

		// Native RETURNING can precede AFTER triggers. Only publish verified stored values.
		$select = $this->selectByKey($table, $returning, $this->keyConditions($table, $key));
		if ($this->dialect->family() !== DatabaseFamily::SqlServer) {
			$select->limit(2);
		}
		$rows = $this->dialect->getWriteReadback()->fetch($select);
		if (count($rows) !== 1) {
			throw new UnsafeWriteException('INSERT RETURNING could not re-read exactly one row by its unique key.');
		}
		if (! $this->hasColumns($rows[0], $returning)) {
			throw new UnsafeWriteException('INSERT readback is missing requested columns.');
		}
		$column = $generated === null ? null : $this->dialect->findColumn($rows[0], $generated);
		$id = $column === null ? null : $rows[0][$column];

		return new WriteResult(1, is_int($id) || is_string($id) ? $id : null, $rows);
	}

	public function compile(PersistenceCommand $command): SqlFragment
	{
		return $this->compiler->compile($command);
	}

	public function execute(PersistenceCommand $command): WriteResult
	{
		if ($command->operation === WriteOperation::INSERT) {
			return $this->insert($command);
		}
		if ($command->returning === []) {
			return $this->executeStatement($command);
		}

		if ($command->operation === WriteOperation::DELETE && $this->dialect->supports(Capability::DeleteReturning)) {
			$write = $this->executeStatement($command);

			return new WriteResult($write->affectedRows, rows: $write->rows, matchedRows: $write->affectedRows);
		}

		$identity = $command->identity ?? $this->identities->primary($command->table)
			?? throw new UnsupportedOperationException('RETURNING requires a stable unique key. Supply WriteIdentity or define a primary key.');

		return (new ReturningExecutor($this->connection, $this->dialect, $this, $identity->columns))->execute($command);
	}

	/** @internal Execute exactly one already planned statement. */
	public function executeStatement(PersistenceCommand $command): WriteResult
	{
		$fragment = $this->compiler->compile($command);
		if ($command->returning !== []) {
			$rows = $this->connection->fetchAll($fragment->sql(), $fragment->parameters());

			return new WriteResult(count($rows), rows: $rows);
		}

		return new WriteResult($this->connection->execute($fragment->sql(), $fragment->parameters()));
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

		foreach ($columns as $column) {
			if ($this->dialect->findColumn($command->values, $column) !== null) {
				throw new UnsafeWriteException('An UPDATE by key cannot assign to a key column.');
			}
		}

		$guard = $this->combineWithKey($command->conditions, $keyConditions);
		$mysql = $family->is(DatabaseFamily::MySQL, DatabaseFamily::MariaDB);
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
			$rows = $this->dialect->getWriteReadback()->fetch($after);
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

		$native = $this->dialect->supports(Capability::DeleteReturning);
		if (! $native) {
			if (! $this->dialect->supports(Capability::SelectForUpdate)) {
				throw new UnsupportedOperationException('DELETE by key requires DELETE RETURNING or SELECT FOR UPDATE.');
			}
			$this->validateRepeatableFilters($command);
		}

		$guard = $this->combineWithKey($command->conditions, $this->keyConditions($command->table, $key));
		$projection = $this->getProjection($command);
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

			$write = $this->executeStatement($delete);
			$this->requireAtMostOneRow($write->affectedRows, 'A DELETE by key');
			$rows = $write->affectedRows === 1 ? ($native ? $write->rows : $before) : [];
			if ($rows !== [] && ! $this->hasColumns($rows[0], $projection)) {
				throw new UnsafeWriteException('DELETE RETURNING did not return the requested physical columns.');
			}

			return new WriteResult($write->affectedRows, rows: $rows, matchedRows: $write->affectedRows);
		});
	}

	/** @return list<string> */
	private function getProjection(PersistenceCommand $command): array
	{
		return in_array('*', $command->returning, true) ? ['*'] : array_values(array_unique($command->returning));
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string> $columns
	 */
	private function hasColumns(array $row, array $columns): bool
	{
		foreach ($columns as $column) {
			if ($column !== '*' && $this->dialect->findColumn($row, $column) === null) {
				return false;
			}
		}

		return true;
	}

	private function sameTable(string $first, string $second): bool
	{
		return $first === $second || ($this->dialect->family() !== DatabaseFamily::PostgreSQL && strcasecmp($first, $second) === 0);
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
