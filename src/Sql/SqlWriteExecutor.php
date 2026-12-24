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

	public function compile(PersistenceCommand $command): SqlFragment
	{
		return $this->compiler->compile($command);
	}

	public function execute(PersistenceCommand $command): WriteResult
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
			$lastId = $this->connection->lastInsertId();
			if ($lastId !== false && $lastId !== '' && $lastId !== '0') {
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
		$keyConditions = new ConditionList();
		$columns = [];
		foreach ($key as $column => $value) {
			if (! is_string($column) || trim($column) === '' || ! is_scalar($value)) {
				throw new InvalidArgumentException('The key must map physical columns to non-null scalar values.');
			}
			$columns[] = $column;
			$keyConditions->add(Expr::column($column)->eq($value));
		}

		foreach (array_keys($command->values) as $column) {
			foreach ($columns as $keyColumn) {
				if ($column === $keyColumn || ($family !== DatabaseFamily::PostgreSQL && strcasecmp($column, $keyColumn) === 0)) {
					throw new UnsafeWriteException('An UPDATE by key cannot assign to a key column.');
				}
			}
		}

		$guard = $this->combineWithKey($command->conditions, $keyConditions);
		$mysql = $family->isMySqlFamily();
		$readBeforeUpdate = $mysql && ! ($this->connection instanceof PdoConnection && $this->connection->updateReportsMatchedRows());
		if ($readBeforeUpdate) {
			$table = SchemaNaming::qualifyTable($command->table, $this->connection->tablePrefix());
			$filter = new RepeatableUpdateFilter(SchemaNaming::tableName($table));
			foreach ($command->conditions->getAll() as $condition) {
				$filter->validate($condition);
			}
		}

		$update = $this->compile(PersistenceCommand::update($command->table, $command->values, $guard));
		if ($readBeforeUpdate) {
			$before = $this->selectByKey($command->table, $columns, $guard)->limit(2)->fetchAllForUpdate();
			$this->requireSingleUpdateRow(count($before));
			if ($before === []) {
				return new WriteResult(0, matchedRows: 0);
			}
		}

		$affected = $this->connection->execute($update->sql(), $update->parameters());
		$this->requireSingleUpdateRow($affected);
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
			$this->requireSingleUpdateRow(count($rows));
		}

		return new WriteResult($affected, rows: $rows, matchedRows: $matched);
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

	private function requireSingleUpdateRow(int $count): void
	{
		if ($count > 1) {
			throw new UnsafeWriteException('An UPDATE by key matched more than one row.');
		}
		if ($count < 0) {
			throw new UnsupportedOperationException('An UPDATE by key requires a reliable affected row count.');
		}
	}
}
