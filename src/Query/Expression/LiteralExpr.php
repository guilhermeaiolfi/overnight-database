<?php

declare(strict_types=1);

namespace ON\Database\Query\Expression;

final class LiteralExpr extends AbstractValueExpression
{
	public function __construct(
		public readonly mixed $value,
	) {
	}
}
