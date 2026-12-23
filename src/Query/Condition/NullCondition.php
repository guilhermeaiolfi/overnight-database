<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

use ON\Database\Query\Expression\ValueExpressionInterface;

final readonly class NullCondition implements ConditionInterface
{
	public function __construct(
		public ValueExpressionInterface $expression,
		public bool $negated = false,
	) {
	}
}
