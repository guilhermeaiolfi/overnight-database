<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

use ON\Database\Query\SelectBuilder;

final readonly class ExistsCondition implements ConditionInterface
{
	public function __construct(public SelectBuilder $query, public bool $negated = false)
	{
	}
}
