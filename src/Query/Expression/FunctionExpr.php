<?php

declare(strict_types=1);

namespace ON\Database\Query\Expression;

/** Portable built-ins only. A zero-argument COUNT denotes COUNT(*). */
final class FunctionExpr extends AbstractValueExpression
{
	/** @param list<ValueExpressionInterface> $arguments */
	public function __construct(
		public readonly string $function,
		public readonly array $arguments,
	) {
		$n = count($arguments);
		$valid = match ($function) {
			'COUNT' => $n <= 1,
			'DATE', 'YEAR', 'MONTH', 'DAY', 'HOUR',
			'COUNT_DISTINCT', 'SUM', 'AVG', 'MIN', 'MAX', 'UPPER', 'LOWER' => $n === 1,
			'COALESCE', 'ADD', 'CONCAT' => $n >= 2,
			default => false,
		};
		if (!$valid) {
			throw new \InvalidArgumentException('Unsupported SQL function or argument count.');
		}
	}
}
