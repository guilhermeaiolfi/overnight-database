<?php

declare(strict_types=1);

namespace ON\Database\Query;

use ON\Database\Query\Condition\ConditionInterface;

final readonly class JoinClause
{
	public function __construct(
		public string $type,
		public string $table,
		public ConditionInterface $on,
		public ?string $alias = null,
	) {
	}
}
