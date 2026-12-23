<?php

declare(strict_types=1);

namespace ON\Database\Query;

use Closure;
use InvalidArgumentException;
use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionItem;
use ON\Database\Query\Condition\ExistsCondition;
use ON\Database\Query\Condition\InCondition;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Condition\NotCondition;
use ON\Database\Query\Condition\NullCondition;
use ON\Database\Query\Condition\RawCondition;
use ON\Database\Query\Expression\AliasedExpr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\FunctionExpr;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\RawExpr;
use ON\Database\Query\Expression\SubqueryExpr;
use ON\Database\Query\Expression\TupleExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\Expression\WindowExpr;
use ON\Database\Query\Sort\Sort;

/** Optional pass over one SQL scope. Nested queries have their own source bindings. */
final readonly class ExprRewriter
{
	/**
	 * @param ?Closure(ValueExpressionInterface):ValueExpressionInterface $leaf
	 * @param ?Closure(SelectBuilder):SelectBuilder $subquery
	 */
	public function __construct(
		private ?Closure $leaf = null,
		private ?Closure $subquery = null,
		private bool $allowOpaque = false,
	) {
	}

	/** @internal A builder copy always isolates nested builders unless the caller handles them. */
	public function forCopy(): self
	{
		return $this->subquery !== null ? $this : new self(
			$this->leaf,
			static fn (SelectBuilder $query): SelectBuilder => $query->copy(),
			$this->allowOpaque,
		);
	}

	public function item(ConditionItem $item): ConditionItem
	{
		$new = $this->condition($item->getCondition());

		return $new === $item->getCondition() ? $item : new ConditionItem($new, $item->getTagSet(), $item->getMeta());
	}

	public function condition(ConditionInterface $condition): ConditionInterface
	{
		if ($condition instanceof ComparisonCondition) {
			$left = $this->expression($condition->left);
			$right = $this->expression($condition->right);

			return $left === $condition->left && $right === $condition->right
				? $condition
				: new ComparisonCondition($left, $condition->operator, $right);
		}
		if ($condition instanceof InCondition) {
			$left = $this->expression($condition->expression);
			$values = is_array($condition->values)
				? array_map($this->expression(...), $condition->values)
				: $this->nested($condition->values);

			return $left === $condition->expression && $values === $condition->values
				? $condition
				: new InCondition($left, $values, $condition->negated);
		}
		if ($condition instanceof NullCondition) {
			$value = $this->expression($condition->expression);

			return $value === $condition->expression
				? $condition
				: new NullCondition($value, $condition->negated);
		}
		if ($condition instanceof LogicalCondition) {
			$parts = array_map($this->condition(...), $condition->conditions);

			return $parts === $condition->conditions
				? $condition
				: new LogicalCondition($condition->operator, $parts);
		}
		if ($condition instanceof NotCondition) {
			$value = $this->condition($condition->condition);

			return $value === $condition->condition
				? $condition
				: new NotCondition($value);
		}
		if ($condition instanceof ExistsCondition) {
			$query = $this->nested($condition->query);

			return $query === $condition->query
				? $condition
				: new ExistsCondition($query, $condition->negated);
		}
		if ($condition instanceof RawCondition || $this->allowOpaque) {
			return $condition;
		}

		throw new InvalidArgumentException('Unknown condition ' . $condition::class);
	}

	public function expression(ValueExpressionInterface $value): ValueExpressionInterface
	{
		if ($value instanceof TupleExpr) {
			$items = array_map($this->expression(...), $value->items);

			return $items === $value->items
				? $value
				: new TupleExpr($items);
		}
		if ($value instanceof FunctionExpr) {
			$args = array_map($this->expression(...), $value->arguments);

			return $args === $value->arguments
				? $value
				: new FunctionExpr($value->function, $args);
		}
		if ($value instanceof SubqueryExpr) {
			$query = $this->nested($value->query);

			return $query === $value->query
				? $value
				: new SubqueryExpr($query);
		}
		if ($value instanceof WindowExpr) {
			$parts = array_map($this->expression(...), $value->partitionBy);
			$order = array_map($this->sort(...), $value->orderBy);

			return $parts === $value->partitionBy && $order === $value->orderBy
				? $value
				: new WindowExpr($value->function, $parts, $order);
		}
		if ($value instanceof ColumnExpr || $value instanceof LiteralExpr || $value instanceof RawExpr) {
			return $this->leaf === null ? $value : ($this->leaf)($value);
		}
		if ($this->allowOpaque) {
			return $value;
		}

		throw new InvalidArgumentException('Unknown expression ' . $value::class);
	}

	public function projection(ValueExpressionInterface|AliasedExpr|string $column): ValueExpressionInterface|AliasedExpr|string
	{
		if (is_string($column)) {
			return $column;
		}
		if (!$column instanceof AliasedExpr) {
			return $this->expression($column);
		}
		$value = $this->expression($column->expression);

		return $value === $column->expression ? $column : new AliasedExpr($value, $column->alias);
	}

	public function sort(Sort $sort): Sort
	{
		$value = $this->expression($sort->expression);

		return $value === $sort->expression ? $sort : new Sort($value, $sort->direction);
	}

	public function nested(SelectBuilder $query): SelectBuilder
	{
		return $this->subquery === null ? $query : ($this->subquery)($query);
	}
}
