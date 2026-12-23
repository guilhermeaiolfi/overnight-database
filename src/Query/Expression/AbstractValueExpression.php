<?php

declare(strict_types=1);

namespace ON\Database\Query\Expression;

use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ComparisonOperator;
use ON\Database\Query\Condition\InCondition;
use ON\Database\Query\Condition\NullCondition;
use ON\Database\Query\SelectBuilder;
use ON\Database\Query\Sort\Sort;
use ON\Database\Query\Sort\SortDirection;

abstract class AbstractValueExpression implements ValueExpressionInterface
{
	final public function eq(mixed $value): ComparisonCondition
	{
		return new ComparisonCondition($this, ComparisonOperator::EQ, self::normalizeOperand($value));
	}

	final public function neq(mixed $value): ComparisonCondition
	{
		return new ComparisonCondition($this, ComparisonOperator::NEQ, self::normalizeOperand($value));
	}

	final public function gt(mixed $value): ComparisonCondition
	{
		return new ComparisonCondition($this, ComparisonOperator::GT, self::normalizeOperand($value));
	}

	final public function gte(mixed $value): ComparisonCondition
	{
		return new ComparisonCondition($this, ComparisonOperator::GTE, self::normalizeOperand($value));
	}

	final public function lt(mixed $value): ComparisonCondition
	{
		return new ComparisonCondition($this, ComparisonOperator::LT, self::normalizeOperand($value));
	}

	final public function lte(mixed $value): ComparisonCondition
	{
		return new ComparisonCondition($this, ComparisonOperator::LTE, self::normalizeOperand($value));
	}

	final public function like(mixed $pattern): ComparisonCondition
	{
		return new ComparisonCondition($this, ComparisonOperator::LIKE, self::normalizeOperand($pattern));
	}

	final public function notLike(mixed $pattern): ComparisonCondition
	{
		return new ComparisonCondition($this, ComparisonOperator::NOT_LIKE, self::normalizeOperand($pattern));
	}

	/** @param iterable<mixed>|SelectBuilder $values */
	final public function in(iterable|SelectBuilder $values): InCondition
	{
		return new InCondition($this, self::normalizeSet($values));
	}

	/** @param iterable<mixed>|SelectBuilder $values */
	final public function notIn(iterable|SelectBuilder $values): InCondition
	{
		return new InCondition($this, self::normalizeSet($values), negated: true);
	}

	/**
	 * @param iterable<mixed>|SelectBuilder $values
	 * @return list<ValueExpressionInterface>|SelectBuilder
	 */
	private static function normalizeSet(iterable|SelectBuilder $values): array|SelectBuilder
	{
		if ($values instanceof SelectBuilder) {
			return $values;
		}

		$normalized = [];
		foreach ($values as $value) {
			$normalized[] = self::normalizeOperand($value);
		}

		return $normalized;
	}

	final public function isNull(): NullCondition
	{
		return new NullCondition($this, negated: false);
	}

	final public function isNotNull(): NullCondition
	{
		return new NullCondition($this, negated: true);
	}

	final public function asc(): Sort
	{
		return new Sort($this, SortDirection::ASC);
	}

	final public function desc(): Sort
	{
		return new Sort($this, SortDirection::DESC);
	}

	final public function as(string $alias): AliasedExpr
	{
		return new AliasedExpr($this, $alias);
	}

	private static function normalizeOperand(mixed $operand): ValueExpressionInterface
	{
		return $operand instanceof ValueExpressionInterface ? $operand : new LiteralExpr($operand);
	}
}
