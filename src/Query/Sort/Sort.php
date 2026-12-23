<?php

declare(strict_types=1);

namespace ON\Database\Query\Sort;

use ON\Database\Query\Expression\ValueExpressionInterface;

final readonly class Sort
{
	public function __construct(
		public ValueExpressionInterface $expression,
		public SortDirection $direction = SortDirection::ASC,
	) {
	}
}
