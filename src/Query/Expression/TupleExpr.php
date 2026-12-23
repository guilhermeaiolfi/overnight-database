<?php

declare(strict_types=1);

namespace ON\Database\Query\Expression;

use InvalidArgumentException;

final class TupleExpr extends AbstractValueExpression
{
	/** @var non-empty-list<ValueExpressionInterface> */
	public readonly array $items;

	/**
	 * @param list<ValueExpressionInterface> $items
	 */
	public function __construct(array $items)
	{
		if ($items === []) {
			throw new InvalidArgumentException('TupleExpr requires at least one expression.');
		}

		$this->items = $items;
	}
}
