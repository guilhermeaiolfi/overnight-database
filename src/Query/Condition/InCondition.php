<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

use ON\Database\Query\Expression\ValueExpressionInterface;

final readonly class InCondition implements ConditionInterface
{
	/**
	 * @param list<ValueExpressionInterface> $values
	 */
	public function __construct(
		public ValueExpressionInterface $expression,
		public array $values,
		public bool $negated = false,
	) {
	}
}
