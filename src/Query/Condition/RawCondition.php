<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

final readonly class RawCondition implements ConditionInterface
{
	/**
	 * @param list<mixed> $parameters
	 */
	public function __construct(
		public string $sql,
		public array $parameters = [],
	) {
	}
}
