<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteOperation;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Sql\Dialect\Capability;
use ON\Database\Sql\Dialect\DialectInterface;

/**
 * Compiles concrete PersistenceCommand instances into parameterized SQL fragments.
 */
final readonly class SqlWriteCompiler
{
	private SqlExpressionCompiler $expressions;

	public function __construct(
		private DialectInterface $dialect,
		private string $tablePrefix = '',
	) {
		$this->expressions = new SqlExpressionCompiler($dialect);
	}

	public function compile(PersistenceCommand $command): SqlFragment
	{
		return match ($command->operation) {
			WriteOperation::INSERT => $this->compileInsert($command),
			WriteOperation::UPDATE => $this->compileUpdate($command),
			WriteOperation::DELETE => $this->compileDelete($command),
		};
	}

	private function compileInsert(PersistenceCommand $command): SqlFragment
	{
		$tableName = SchemaNaming::qualifyTable($command->table, $this->tablePrefix);
		$quotedTable = $this->dialect->quoteQualified(...explode('.', $tableName));

		$columns = [];
		$placeholders = [];
		$params = [];

		foreach ($command->values as $column => $value) {
			$columns[] = $this->dialect->quoteIdentifier($column);
			if ($value instanceof ValueExpressionInterface) {
				$expr = $this->expressions->compileExpression($value);
				$placeholders[] = $expr->sql();
				$params = [...$params, ...$expr->parameters()];
			} else {
				$placeholders[] = '?';
				$params[] = $value;
			}
		}

		$outputClause = '';
		$returningClause = '';

		if ($command->returning !== []) {
			if (! $this->dialect->supports(Capability::InsertReturning)) {
				throw new UnsupportedOperationException(sprintf(
					'INSERT RETURNING is not supported on dialect "%s".',
					$this->dialect->family()->value,
				));
			}

			if ($this->dialect->usesOutputClause()) {
				$outputClause = ' OUTPUT ' . $this->compileOutputColumns('INSERTED', $command->returning);
			} else {
				$returningClause = ' RETURNING ' . $this->compileReturningColumns($command->returning);
			}
		}

		if ($columns === []) {
			$defaults = match ($this->dialect->family()) {
				DatabaseFamily::Sqlite, DatabaseFamily::PostgreSQL, DatabaseFamily::SqlServer => ' DEFAULT VALUES',
				DatabaseFamily::MySQL, DatabaseFamily::MariaDB => ' () VALUES ()',
				default => throw new UnsupportedOperationException('Default-only INSERT is not supported on this dialect.'),
			};

			return SqlFragment::withParameters("INSERT INTO {$quotedTable}{$outputClause}{$defaults}{$returningClause}", []);
		}

		$conflictClause = '';
		if ($command->conflictColumns !== null) {
			if (! $this->dialect->supports(Capability::OnConflictDoNothing)) {
				throw new UnsupportedOperationException(sprintf(
					'ignoreConflictOn() is not supported on dialect "%s".',
					$this->dialect->family()->value,
				));
			}

			$conflictClause = $command->conflictColumns === []
				? ' ON CONFLICT DO NOTHING'
				: sprintf(
					' ON CONFLICT (%s) DO NOTHING',
					implode(', ', array_map($this->dialect->quoteIdentifier(...), $command->conflictColumns)),
				);
		}

		$sql = sprintf(
			'INSERT INTO %s (%s)%s VALUES (%s)%s%s',
			$quotedTable,
			implode(', ', $columns),
			$outputClause,
			implode(', ', $placeholders),
			$conflictClause,
			$returningClause,
		);

		return SqlFragment::withParameters($sql, $params);
	}

	private function compileUpdate(PersistenceCommand $command): SqlFragment
	{
		if (! $command->all && ! ConditionList::hasEffectiveFilter($command->conditions->getAll())) {
			throw UnsafeWriteException::missingFilter('UPDATE', $command->table);
		}

		$tableName = SchemaNaming::qualifyTable($command->table, $this->tablePrefix);
		$quotedTable = $this->dialect->quoteQualified(...explode('.', $tableName));

		$assignments = [];
		$params = [];

		foreach ($command->values as $column => $value) {
			$quotedCol = $this->dialect->quoteIdentifier($column);
			if ($value instanceof ValueExpressionInterface) {
				$expr = $this->expressions->compileExpression($value);
				$assignments[] = sprintf('%s = %s', $quotedCol, $expr->sql());
				$params = [...$params, ...$expr->parameters()];
			} else {
				$assignments[] = sprintf('%s = ?', $quotedCol);
				$params[] = $value;
			}
		}

		$outputClause = '';
		$returningClause = '';

		if ($command->returning !== []) {
			if (! $this->dialect->supports(Capability::UpdateReturning)) {
				throw new UnsupportedOperationException(sprintf(
					'UPDATE RETURNING is not supported on dialect "%s".',
					$this->dialect->family()->value,
				));
			}

			if ($this->dialect->usesOutputClause()) {
				$outputClause = ' OUTPUT ' . $this->compileOutputColumns('INSERTED', $command->returning);
			} else {
				$returningClause = ' RETURNING ' . $this->compileReturningColumns($command->returning);
			}
		}

		$whereClause = '';
		if (! $command->conditions->isEmpty()) {
			$where = $this->expressions->compileConditionList($command->conditions, stripQualifier: SchemaNaming::tableName($tableName));
			$whereClause = ' WHERE ' . $where->sql();
			$params = [...$params, ...$where->parameters()];
		}

		$sql = sprintf(
			'UPDATE %s SET %s%s%s%s',
			$quotedTable,
			implode(', ', $assignments),
			$outputClause,
			$whereClause,
			$returningClause,
		);

		return SqlFragment::withParameters($sql, $params);
	}

	private function compileDelete(PersistenceCommand $command): SqlFragment
	{
		if (! $command->all && ! ConditionList::hasEffectiveFilter($command->conditions->getAll())) {
			throw UnsafeWriteException::missingFilter('DELETE', $command->table);
		}

		$tableName = SchemaNaming::qualifyTable($command->table, $this->tablePrefix);
		$quotedTable = $this->dialect->quoteQualified(...explode('.', $tableName));

		$outputClause = '';
		$returningClause = '';

		if ($command->returning !== []) {
			if (! $this->dialect->supports(Capability::DeleteReturning)) {
				throw new UnsupportedOperationException(sprintf(
					'DELETE RETURNING is not supported on dialect "%s".',
					$this->dialect->family()->value,
				));
			}

			if ($this->dialect->usesOutputClause()) {
				$outputClause = ' OUTPUT ' . $this->compileOutputColumns('DELETED', $command->returning);
			} else {
				$returningClause = ' RETURNING ' . $this->compileReturningColumns($command->returning, SchemaNaming::tableName($tableName));
			}
		}

		$params = [];
		$whereClause = '';
		if (! $command->conditions->isEmpty()) {
			$where = $this->expressions->compileConditionList($command->conditions, stripQualifier: SchemaNaming::tableName($tableName));
			$whereClause = ' WHERE ' . $where->sql();
			$params = $where->parameters();
		}

		$sql = sprintf(
			'DELETE FROM %s%s%s%s',
			$quotedTable,
			$outputClause,
			$whereClause,
			$returningClause,
		);

		return SqlFragment::withParameters($sql, $params);
	}

	/**
	 * @param list<string> $columns
	 */
	private function compileReturningColumns(array $columns, ?string $table = null): string
	{
		return implode(', ', array_map(
			fn (string $col): string => $col === '*' ? '*' : (
				$table !== null && $this->dialect->family() === DatabaseFamily::Sqlite
					? $this->dialect->quoteQualified($table, $col)
					: $this->dialect->quoteIdentifier($col)
			),
			$columns,
		));
	}

	/**
	 * @param list<string> $columns
	 */
	private function compileOutputColumns(string $prefix, array $columns): string
	{
		return implode(', ', array_map(
			fn (string $col): string => $col === '*'
				? $prefix . '.*'
				: $prefix . '.' . $this->dialect->quoteIdentifier($col),
			$columns,
		));
	}
}
