<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

final readonly class NotCondition implements ConditionInterface
{
	public function __construct(
		public ConditionInterface $condition,
	) {
	}
}
