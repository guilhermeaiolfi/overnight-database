<?php

declare(strict_types=1);

namespace ON\Database\Query\Expression;

use InvalidArgumentException;

class ColumnExpr extends AbstractValueExpression
{
	public function __construct(
		public readonly string $name,
		public readonly ?string $qualifier = null,
	) {
		if (trim($name) === '') {
			throw new InvalidArgumentException('Column name cannot be empty.');
		}
	}
}
