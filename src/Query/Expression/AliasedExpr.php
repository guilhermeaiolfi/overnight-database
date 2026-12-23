<?php

declare(strict_types=1);

namespace ON\Database\Query\Expression;

use InvalidArgumentException;

final readonly class AliasedExpr
{
	public function __construct(
		public ValueExpressionInterface $expression,
		public string $alias,
	) {
		if (trim($alias) === '') {
			throw new InvalidArgumentException('Expression alias cannot be empty.');
		}
	}
}
