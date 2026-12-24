<?php

declare(strict_types=1);

namespace ON\Database\Query;

use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Table;

/** A filter local to the next builder. The original table handle stays reusable. */
final readonly class FilteredTable
{
	public function __construct(private Table $table, private ConditionInterface $condition)
	{
	}

	public function delete(): DeleteBuilder
	{
		return $this->table->delete()->where($this->condition);
	}

	/** @param array<string, mixed> $values */
	public function update(array $values = []): UpdateBuilder
	{
		return $this->table->update($values)->where($this->condition);
	}
}
