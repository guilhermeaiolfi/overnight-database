<?php

declare(strict_types=1);

namespace ON\Database\Query;

use InvalidArgumentException;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Condition\LogicalOperator;
use ON\Database\Query\Condition\NotCondition;
use ON\Database\Query\Condition\RawCondition;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\RawExpr;

/**
 * Static helpers for composing conditions and expressions.
 */
final class Expr
{
	public static function and(ConditionInterface ...$conditions): LogicalCondition
	{
		if ($conditions === []) {
			throw new InvalidArgumentException('Expr::and() requires at least one condition.');
		}

		return new LogicalCondition(LogicalOperator::AND, array_values($conditions));
	}

	public static function or(ConditionInterface ...$conditions): LogicalCondition
	{
		if ($conditions === []) {
			throw new InvalidArgumentException('Expr::or() requires at least one condition.');
		}

		return new LogicalCondition(LogicalOperator::OR, array_values($conditions));
	}

	public static function not(ConditionInterface $condition): NotCondition
	{
		return new NotCondition($condition);
	}

	/**
	 * @param list<mixed> $parameters
	 */
	public static function raw(string $sql, array $parameters = []): RawExpr
	{
		return new RawExpr($sql, $parameters);
	}

	/**
	 * @param list<mixed> $parameters
	 */
	public static function rawCondition(string $sql, array $parameters = []): RawCondition
	{
		return new RawCondition($sql, $parameters);
	}

	public static function literal(mixed $value): LiteralExpr
	{
		return new LiteralExpr($value);
	}

	public static function column(string $name, ?string $qualifier = null): ColumnExpr
	{
		return new ColumnExpr($name, $qualifier);
	}
}
