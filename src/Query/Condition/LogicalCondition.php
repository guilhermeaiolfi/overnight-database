<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

use InvalidArgumentException;

final readonly class LogicalCondition implements ConditionInterface
{
	/**
	 * @param list<ConditionInterface> $conditions
	 */
	public function __construct(
		public LogicalOperator $operator,
		public array $conditions,
	) {
		if ($conditions === []) {
			throw new InvalidArgumentException('LogicalCondition requires at least one condition.');
		}
	}
}
