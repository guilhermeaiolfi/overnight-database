<?php

declare(strict_types=1);

namespace ON\Database\Query\Write;

use InvalidArgumentException;

/** Stable non-null unique key on a transactional table. */
final readonly class WriteIdentity
{
	/** @var non-empty-list<string> */
	public array $columns;

	/** @param list<string> $columns */
	public function __construct(array $columns, public bool $autoIncrement = false)
	{
		if ($columns === [] || count(array_unique($columns)) !== count($columns)
			|| ($autoIncrement && count($columns) !== 1)
		) {
			throw new InvalidArgumentException('Expected distinct key columns or one auto-increment column.');
		}
		foreach ($columns as $column) {
			if (trim($column) === '' || $column === '*') {
				throw new InvalidArgumentException('Expected physical key columns.');
			}
		}
		$this->columns = $columns;
	}
}
