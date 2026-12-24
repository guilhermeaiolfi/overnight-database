<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use BackedEnum;
use DateTimeInterface;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\InCondition;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Condition\NotCondition;
use ON\Database\Query\Condition\NullCondition;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\FunctionExpr;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\TupleExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;

/** @internal Validates filters shared by a locking read and its guarded write. */
final readonly class RepeatableUpdateFilter
{
	public function __construct(
		private string $tableQualifier,
		private string $operation = 'UPDATE',
	) {
	}

	public function validate(ConditionInterface $condition): void
	{
		if ($condition instanceof LogicalCondition) {
			foreach ($condition->conditions as $child) {
				$this->validate($child);
			}

			return;
		}
		if ($condition instanceof NotCondition) {
			$this->validate($condition->condition);

			return;
		}

		$expressions = match (true) {
			$condition instanceof ComparisonCondition => [$condition->left, $condition->right],
			$condition instanceof NullCondition => [$condition->expression],
			$condition instanceof InCondition && is_array($condition->values) => [$condition->expression, ...$condition->values],
			default => throw $this->unsupported(),
		};
		foreach ($expressions as $expression) {
			$this->validateExpression($expression);
		}
	}

	private function validateExpression(ValueExpressionInterface $expression): void
	{
		if ($expression instanceof ColumnExpr) {
			if ($expression->qualifier === null || $expression->qualifier === $this->tableQualifier) {
				return;
			}
			throw $this->unsupported();
		}
		if ($expression instanceof LiteralExpr) {
			$value = $expression->value;
			if ($value === null || is_scalar($value) || $value instanceof BackedEnum || $value instanceof DateTimeInterface) {
				return;
			}
			throw self::unsupported();
		}

		$children = match (true) {
			$expression instanceof TupleExpr => $expression->items,
			$expression instanceof FunctionExpr && in_array($expression->function, [
				'DATE', 'YEAR', 'MONTH', 'DAY', 'HOUR', 'UPPER', 'LOWER', 'COALESCE', 'ADD', 'CONCAT',
			], true) => $expression->arguments,
			default => throw $this->unsupported(),
		};
		foreach ($children as $child) {
			$this->validateExpression($child);
		}
	}

	private function unsupported(): UnsupportedOperationException
	{
		$message = $this->operation === 'UPDATE'
			? 'MySQL and MariaDB UPDATE by key require repeatable filters on the target row.'
			: "{$this->operation} by key requires repeatable filters on the target row.";

		return new UnsupportedOperationException($message);
	}
}
