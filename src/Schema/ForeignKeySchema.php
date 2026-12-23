<?php

declare(strict_types=1);

namespace ON\Database\Schema;

final readonly class ForeignKeySchema
{
	/**
	 * @param non-empty-list<string> $columns
	 * @param non-empty-list<string> $referencedColumns
	 */
	public function __construct(
		public string $name,
		public array $columns,
		public string $referencedTable,
		public array $referencedColumns,
		public ForeignKeyAction $onDelete = ForeignKeyAction::NO_ACTION,
		public ForeignKeyAction $onUpdate = ForeignKeyAction::NO_ACTION,
	) {
	}
}
