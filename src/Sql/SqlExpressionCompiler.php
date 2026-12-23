<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ComparisonOperator;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\ExistsCondition;
use ON\Database\Query\Condition\InCondition;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Condition\NotCondition;
use ON\Database\Query\Condition\NullCondition;
use ON\Database\Query\Condition\RawCondition;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\FunctionExpr;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\RawExpr;
use ON\Database\Query\Expression\SubqueryExpr;
use ON\Database\Query\Expression\TupleExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\Expression\WindowExpr;
use ON\Database\Query\SelectBuilder;
use ON\Database\Query\Sort\Sort;
use ON\Database\Sql\Dialect\DialectInterface;

/**
 * Compiles expressions, conditions, and sorts into parameterized SQL fragments.
 */
final readonly class SqlExpressionCompiler
{
	public function __construct(
		private DialectInterface $dialect,
	) {
	}

	public function compileConditionList(
		ConditionList $list,
		?string $defaultQualifier = null,
		?string $stripQualifier = null,
	): SqlFragment {
		$conditions = $list->getAll();
		if ($conditions === []) {
			return SqlFragment::raw('');
		}

		$parts = [];
		$params = [];

		foreach ($conditions as $condition) {
			$compiled = $this->compileCondition($condition, $defaultQualifier, $stripQualifier);
			$parts[] = count($conditions) > 1 && $condition instanceof LogicalCondition
				? '(' . $compiled->sql() . ')'
				: $compiled->sql();
			$params = [...$params, ...$compiled->parameters()];
		}

		return SqlFragment::withParameters(implode(' AND ', $parts), $params);
	}

	public function compileCondition(
		ConditionInterface $condition,
		?string $defaultQualifier = null,
		?string $stripQualifier = null,
	): SqlFragment {
		return match (true) {
			$condition instanceof ExistsCondition => $this->compileExists($condition),
			$condition instanceof ComparisonCondition => $this->compileComparison($condition, $defaultQualifier, $stripQualifier),
			$condition instanceof NullCondition => $this->compileNull($condition, $defaultQualifier, $stripQualifier),
			$condition instanceof InCondition => $this->compileIn($condition, $defaultQualifier, $stripQualifier),
			$condition instanceof LogicalCondition => $this->compileLogical($condition, $defaultQualifier, $stripQualifier),
			$condition instanceof NotCondition => $this->compileNot($condition, $defaultQualifier, $stripQualifier),
			$condition instanceof RawCondition => SqlFragment::withParameters($condition->sql, $condition->parameters),
			default => throw new UnsupportedOperationException(sprintf(
				'Unsupported condition class "%s".',
				$condition::class,
			)),
		};
	}

	public function compileExpression(
		ValueExpressionInterface $expression,
		?string $defaultQualifier = null,
		?string $stripQualifier = null,
	): SqlFragment {
		if ($expression instanceof ColumnExpr) {
			$qualifier = $expression->qualifier ?? $defaultQualifier;
			if ($stripQualifier !== null && $qualifier === $stripQualifier) {
				$qualifier = null;
			}

			return $qualifier !== null
				? SqlFragment::raw($this->dialect->quoteQualified($qualifier, $expression->name))
				: SqlFragment::raw($this->dialect->quoteIdentifier($expression->name));
		}

		if ($expression instanceof WindowExpr) {
			return $this->compileWindow($expression, $defaultQualifier);
		}

		if ($expression instanceof FunctionExpr) {
			return $this->compileFunction($expression, $defaultQualifier, $stripQualifier);
		}

		if ($expression instanceof SubqueryExpr) {
			$inner = $expression->query->toSql(nested: true);

			return new SqlFragment('(' . $inner->sql() . ')', $inner->parameters());
		}

		if ($expression instanceof TupleExpr) {
			if ($this->dialect->family() === DatabaseFamily::SqlServer) {
				throw new UnsupportedOperationException('SQL Server does not support row value comparisons.');
			}
			[$parts, $params] = $this->compileItems($expression->items, $defaultQualifier, $stripQualifier);

			return new SqlFragment('(' . implode(', ', $parts) . ')', $params);
		}

		if ($expression instanceof LiteralExpr) {
			return SqlFragment::withParameters('?', [$expression->value]);
		}

		if ($expression instanceof RawExpr) {
			return SqlFragment::withParameters($expression->sql, $expression->parameters);
		}

		throw new UnsupportedOperationException(sprintf(
			'Unsupported value expression class "%s".',
			$expression::class,
		));
	}

	public function compileSort(Sort $sort, ?string $defaultQualifier = null): SqlFragment
	{
		$expr = $this->compileExpression($sort->expression, $defaultQualifier);

		return SqlFragment::withParameters(
			$expr->sql() . ' ' . $sort->direction->value,
			$expr->parameters(),
		);
	}

	private function compileComparison(ComparisonCondition $condition, ?string $defaultQualifier, ?string $stripQualifier): SqlFragment
	{
		$left = $this->compileExpression($condition->left, $defaultQualifier, $stripQualifier);

		if ($condition->right instanceof LiteralExpr && $condition->right->value === null) {
			if ($condition->operator === ComparisonOperator::EQ) {
				return SqlFragment::withParameters($left->sql() . ' IS NULL', $left->parameters());
			}
			if ($condition->operator === ComparisonOperator::NEQ) {
				return SqlFragment::withParameters($left->sql() . ' IS NOT NULL', $left->parameters());
			}
		}

		$right = $this->compileExpression($condition->right, $defaultQualifier, $stripQualifier);

		return SqlFragment::withParameters(
			sprintf('%s %s %s', $left->sql(), $condition->operator->value, $right->sql()),
			[...$left->parameters(), ...$right->parameters()],
		);
	}

	private function compileNull(NullCondition $condition, ?string $defaultQualifier, ?string $stripQualifier): SqlFragment
	{
		$expr = $this->compileExpression($condition->expression, $defaultQualifier, $stripQualifier);
		$op = $condition->negated ? 'IS NOT NULL' : 'IS NULL';

		return SqlFragment::withParameters($expr->sql() . ' ' . $op, $expr->parameters());
	}

	/**
	 * @param list<ValueExpressionInterface|Sort> $items
	 * @return array{list<string>, list<mixed>}
	 */
	private function compileItems(array $items, ?string $qualifier, ?string $strip = null): array
	{
		$sql = [];
		$params = [];
		foreach ($items as $item) {
			$fragment = $item instanceof Sort
				? $this->compileSort($item, $qualifier)
				: $this->compileExpression($item, $qualifier, $strip);
			$sql[] = $fragment->sql();
			array_push($params, ...$fragment->parameters());
		}

		return [$sql, $params];
	}

	private function compileWindow(WindowExpr $expression, ?string $qualifier): SqlFragment
	{
		if ($expression->orderBy === [] && $this->dialect->family() === DatabaseFamily::SqlServer) {
			throw new UnsupportedOperationException('SQL Server ranking functions require ORDER BY.');
		}

		$parts = [];
		$params = [];
		foreach (['PARTITION BY' => $expression->partitionBy, 'ORDER BY' => $expression->orderBy] as $clause => $items) {
			if ($items !== []) {
				[$sql, $bindings] = $this->compileItems($items, $qualifier);
				$parts[] = $clause . ' ' . implode(', ', $sql);
				array_push($params, ...$bindings);
			}
		}

		return new SqlFragment($expression->function . '() OVER (' . implode(' ', $parts) . ')', $params);
	}

	private function compileFunction(FunctionExpr $expression, ?string $qualifier, ?string $strip): SqlFragment
	{
		[$args, $params] = $this->compileItems($expression->arguments, $qualifier, $strip);
		$sql = match ($expression->function) {
			'DATE' => match ($this->dialect->family()) {
				DatabaseFamily::PostgreSQL, DatabaseFamily::SqlServer => 'CAST(' . $args[0] . ' AS DATE)',
				DatabaseFamily::Sqlite => 'date(' . $args[0] . ')',
				default => 'DATE(' . $args[0] . ')',
			},
			'YEAR', 'MONTH', 'DAY', 'HOUR' => $this->datePart($expression->function, $args[0]),
			'ADD' => '(' . implode(' + ', $args) . ')',
			'COUNT_DISTINCT' => 'COUNT(DISTINCT ' . $args[0] . ')',
			'COUNT' => 'COUNT(' . ($args[0] ?? '*') . ')',
			'CONCAT' => match ($this->dialect->family()) {
				DatabaseFamily::Sqlite, DatabaseFamily::PostgreSQL => '(' . implode(' || ', $args) . ')',
				default => 'CONCAT(' . implode(', ', $args) . ')',
			},
			default => $expression->function . '(' . implode(', ', $args) . ')',
		};

		return new SqlFragment($sql, $params);
	}

	private function datePart(string $part, string $value): string
	{
		$format = ['YEAR' => '%Y', 'MONTH' => '%m', 'DAY' => '%d', 'HOUR' => '%H'][$part];

		return match ($this->dialect->family()) {
			DatabaseFamily::Sqlite => "CAST(strftime('$format', $value) AS INTEGER)",
			DatabaseFamily::PostgreSQL => "CAST(EXTRACT($part FROM $value) AS INTEGER)",
			DatabaseFamily::SqlServer => "DATEPART($part, $value)",
			DatabaseFamily::MySQL, DatabaseFamily::MariaDB => "$part($value)",
			default => throw new UnsupportedOperationException('Date extraction requires a known dialect.'),
		};
	}

	private function compileExists(ExistsCondition $condition): SqlFragment
	{
		$inner = $condition->query->toSql(nested: true);

		return new SqlFragment(($condition->negated ? 'NOT ' : '') . 'EXISTS (' . $inner->sql() . ')', $inner->parameters());
	}

	private function compileIn(InCondition $condition, ?string $defaultQualifier, ?string $stripQualifier): SqlFragment
	{
		if ($condition->values === []) {
			return SqlFragment::raw($condition->negated ? '1 = 1' : '1 = 0');
		}

		$expr = $this->compileExpression($condition->expression, $defaultQualifier, $stripQualifier);
		if ($condition->values instanceof SelectBuilder) {
			$inner = $condition->values->toSql(nested: true);

			return new SqlFragment(
				$expr->sql() . ($condition->negated ? ' NOT IN (' : ' IN (') . $inner->sql() . ')',
				[...$expr->parameters(), ...$inner->parameters()],
			);
		}
		[$placeholders, $bindings] = $this->compileItems($condition->values, $defaultQualifier, $stripQualifier);
		$params = [...$expr->parameters(), ...$bindings];
		$op = $condition->negated ? 'NOT IN' : 'IN';

		return SqlFragment::withParameters(
			sprintf('%s %s (%s)', $expr->sql(), $op, implode(', ', $placeholders)),
			$params,
		);
	}

	private function compileLogical(LogicalCondition $condition, ?string $defaultQualifier, ?string $stripQualifier): SqlFragment
	{
		$parts = [];
		$params = [];

		foreach ($condition->conditions as $child) {
			$compiled = $this->compileCondition($child, $defaultQualifier, $stripQualifier);
			$parts[] = $child instanceof LogicalCondition
				? '(' . $compiled->sql() . ')'
				: $compiled->sql();
			$params = [...$params, ...$compiled->parameters()];
		}

		return SqlFragment::withParameters(implode(' ' . $condition->operator->value . ' ', $parts), $params);
	}

	private function compileNot(NotCondition $condition, ?string $defaultQualifier, ?string $stripQualifier): SqlFragment
	{
		$compiled = $this->compileCondition($condition->condition, $defaultQualifier, $stripQualifier);

		return SqlFragment::withParameters('NOT (' . $compiled->sql() . ')', $compiled->parameters());
	}
}
