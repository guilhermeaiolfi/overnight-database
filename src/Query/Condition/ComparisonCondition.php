<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

use ON\Database\Query\Expression\ValueExpressionInterface;

final readonly class ComparisonCondition implements ConditionInterface
{
	public function __construct(
		public ValueExpressionInterface $left,
		public ComparisonOperator $operator,
		public ValueExpressionInterface $right,
	) {
	}
}
