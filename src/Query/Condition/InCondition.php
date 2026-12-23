<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\SelectBuilder;

final readonly class InCondition implements ConditionInterface
{
	/**
	 * @param list<ValueExpressionInterface>|SelectBuilder $values
	 */
	public function __construct(
		public ValueExpressionInterface $expression,
		public array|SelectBuilder $values,
		public bool $negated = false,
	) {
	}
}
