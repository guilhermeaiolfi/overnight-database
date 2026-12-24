<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Expression\AliasedExpr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\SelectBuilder;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Sql\Dialect\DialectInterface;

final readonly class SqlSelectCompiler
{
	private SqlExpressionCompiler $expressions;

	public function __construct(
		private DialectInterface $dialect,
		private string $tablePrefix = '',
	) {
		$this->expressions = new SqlExpressionCompiler($dialect);
	}

	public function compile(SelectBuilder $query, bool $nested = false): SqlFragment
	{
		$sqlServer = $this->dialect->family() === DatabaseFamily::SqlServer;
		$topZero = $sqlServer && $query->getLimit() === 0;
		$params = $topZero ? [0] : [];
		$mainQualifier = $this->mainQualifier($query);
		$distinct = $query->isDistinct() ? 'DISTINCT ' : '';
		$top = $topZero ? 'TOP (?) ' : '';
		$columnsSql = $this->compileColumns($query, $mainQualifier, $params);
		$fromSql = $this->compileFrom($query, $params);

		$sql = sprintf('SELECT %s%s%s FROM %s', $distinct, $top, $columnsSql, $fromSql);

		foreach ($query->getJoins() as $join) {
			$joinTable = SchemaNaming::qualifyTable($join->table, $this->tablePrefix);
			$joinTarget = $this->dialect->quoteQualified(...explode('.', $joinTable));
			if ($join->alias !== null) {
				$joinTarget .= ' AS ' . $this->dialect->quoteIdentifier($join->alias);
			}
			$on = $this->expressions->compileCondition($join->on);
			$sql .= sprintf(' %s JOIN %s ON %s', $join->type, $joinTarget, $on->sql());
			$params = [...$params, ...$on->parameters()];
		}

		if (! $query->conditions()->isEmpty()) {
			$where = $this->expressions->compileConditionList($query->conditions(), $mainQualifier);
			$sql .= ' WHERE ' . $where->sql();
			$params = [...$params, ...$where->parameters()];
		}

		$projectionAliases = $this->projectionAliases($query);

		$groups = $query->getGroupBy();
		if ($groups !== []) {
			$groupParts = [];
			foreach ($groups as $group) {
				$qualifier = ($group instanceof ColumnExpr && $group->qualifier === null && isset($projectionAliases[$group->name]))
					? null
					: $mainQualifier;
				$compiled = $this->expressions->compileExpression($group, $qualifier);
				$groupParts[] = $compiled->sql();
				$params = [...$params, ...$compiled->parameters()];
			}
			$sql .= ' GROUP BY ' . implode(', ', $groupParts);
		}

		if (! $query->havingConditions()->isEmpty()) {
			$having = $this->expressions->compileConditionList($query->havingConditions(), $mainQualifier);
			$sql .= ' HAVING ' . $having->sql();
			$params = [...$params, ...$having->parameters()];
		}

		$sorts = $query->getOrderBy();
		if ($sorts !== []) {
			$orderParts = [];
			foreach ($sorts as $sort) {
				$expr = $sort->expression;
				$qualifier = ($expr instanceof ColumnExpr && $expr->qualifier === null && isset($projectionAliases[$expr->name]))
					? null
					: $mainQualifier;
				$compiled = $this->expressions->compileSort($sort, $qualifier);
				$orderParts[] = $compiled->sql();
				$params = [...$params, ...$compiled->parameters()];
			}
			$sql .= ' ORDER BY ' . implode(', ', $orderParts);
		}

		if ($topZero) {
			return SqlFragment::withParameters($sql, $params);
		}

		$offset = $query->getOffset();
		if ($sqlServer) {
			if ($sorts === [] && ($query->getLimit() !== null || $offset !== null)) {
				$sql .= ' ORDER BY (SELECT NULL)';
			} elseif ($nested && $sorts !== []) {
				$offset ??= 0;
			}
		}

		$limitOffset = $this->dialect->compileLimitOffset($query->getLimit(), $offset);
		if ($limitOffset->sql() !== '') {
			$sql .= ' ' . $limitOffset->sql();
			$params = [...$params, ...$limitOffset->parameters()];
		}

		return SqlFragment::withParameters($sql, $params);
	}

	public function compileCount(SelectBuilder $query): SqlFragment
	{
		$innerQuery = $query->cloneForAggregate(clearOrder: true, clearLimitOffset: true);
		if ($this->canProjectConstantForCount($innerQuery)) {
			$innerQuery->selectRaw('1');
		}

		$inner = $this->compile($innerQuery, nested: true);

		$sql = sprintf('SELECT COUNT(*) AS %s FROM (%s) AS %s',
			$this->dialect->quoteIdentifier('aggregate_count'),
			$inner->sql(),
			$this->dialect->quoteIdentifier('on_count_subquery'),
		);

		return SqlFragment::withParameters($sql, $inner->parameters());
	}

	public function compileForUpdate(SelectBuilder $query): SqlFragment
	{
		if (! in_array($this->dialect->family(), [DatabaseFamily::MySQL, DatabaseFamily::MariaDB, DatabaseFamily::PostgreSQL], true)) {
			throw new UnsupportedOperationException('This dialect does not support SELECT FOR UPDATE.');
		}
		if ($query->getDerivedSource() !== null || $query->getJoins() !== [] || $query->isDistinct()
			|| $query->getGroupBy() !== [] || ! $query->havingConditions()->isEmpty()
		) {
			throw new UnsupportedOperationException('SELECT FOR UPDATE requires a base table query without joins or aggregation.');
		}
		foreach ($query->getColumns() as $column) {
			$expression = $column instanceof AliasedExpr ? $column->expression : $column;
			if (! is_string($expression) && ! $expression instanceof ColumnExpr) {
				throw new UnsupportedOperationException('SELECT FOR UPDATE requires a projection of base table columns.');
			}
		}

		$querySql = $this->compile($query);

		return SqlFragment::withParameters($querySql->sql() . ' FOR UPDATE', $querySql->parameters());
	}

	public function compileExists(SelectBuilder $query): SqlFragment
	{
		$effectiveLimit = $query->getLimit() === 0 ? 0 : 1;
		$probe = $query->cloneForAggregate(clearOrder: false, clearLimitOffset: false)
			->limit($effectiveLimit);

		$columns = $probe->getColumns();
		if (! $probe->isDistinct() && ($columns === [] || $columns === ['*'])) {
			$probe->selectRaw('1');
		}

		return $this->compile($probe);
	}

	/**
	 * @param list<mixed> $params
	 */
	private function compileColumns(SelectBuilder $query, string $mainQualifier, array &$params): string
	{
		$columns = $query->getColumns();
		if ($columns === []) {
			return '*';
		}

		$parts = [];
		foreach ($columns as $column) {
			if ($column instanceof AliasedExpr) {
				$expr = $this->expressions->compileExpression($column->expression, $mainQualifier);
				$parts[] = $expr->sql() . ' AS ' . $this->dialect->quoteIdentifier($column->alias);
				$params = [...$params, ...$expr->parameters()];
			} elseif ($column instanceof ValueExpressionInterface) {
				$expr = $this->expressions->compileExpression($column, $mainQualifier);
				$parts[] = $expr->sql();
				$params = [...$params, ...$expr->parameters()];
			} elseif ($column === '*') {
				$parts[] = '*';
			} else {
				$expr = $this->expressions->compileExpression(new ColumnExpr($column, $mainQualifier));
				$parts[] = $expr->sql();
			}
		}

		return implode(', ', $parts);
	}

	private function canProjectConstantForCount(SelectBuilder $query): bool
	{
		if ($query->isDistinct() || ! $query->havingConditions()->isEmpty()) {
			return false;
		}

		foreach ($query->getColumns() as $column) {
			if (! is_string($column) && ! $column instanceof ColumnExpr) {
				return false;
			}
		}

		return true;
	}

	private function mainQualifier(SelectBuilder $query): string
	{
		return $query->getAlias() ?? SchemaNaming::tableName(SchemaNaming::qualifyTable($query->getTable(), $this->tablePrefix));
	}

	/**
	 * @return array<string, true>
	 */
	private function projectionAliases(SelectBuilder $query): array
	{
		$aliases = [];
		foreach ($query->getColumns() as $column) {
			if ($column instanceof AliasedExpr) {
				$aliases[$column->alias] = true;
			}
		}

		return $aliases;
	}

	/** @param list<mixed> $params */
	private function compileFrom(SelectBuilder $query, array &$params): string
	{
		if (($inner = $query->getDerivedSource()) !== null) {
			$fragment = $this->compile($inner, nested: true);
			array_push($params, ...$fragment->parameters());

			return '(' . $fragment->sql() . ') AS ' . $this->dialect->quoteIdentifier($this->mainQualifier($query));
		}

		$tableName = SchemaNaming::qualifyTable($query->getTable(), $this->tablePrefix);
		$from = $this->dialect->quoteQualified(...explode('.', $tableName));

		if ($query->getAlias() !== null) {
			$from .= ' AS ' . $this->dialect->quoteIdentifier($query->getAlias());
		}

		return $from;
	}
}
