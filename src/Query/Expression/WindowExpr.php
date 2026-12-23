<?php

declare(strict_types=1);

namespace ON\Database\Query\Expression;

use ON\Database\Query\Sort\Sort;

final class WindowExpr extends AbstractValueExpression
{
	/**
	 * @param list<ValueExpressionInterface> $partitionBy
	 * @param list<Sort> $orderBy
	 */
	public function __construct(
		public readonly string $function,
		public readonly array $partitionBy = [],
		public readonly array $orderBy = [],
	) {
		if (!in_array($function, ['ROW_NUMBER', 'RANK', 'DENSE_RANK'], true)) {
			throw new \InvalidArgumentException('Unsupported ranking function.');
		}
	}
}
