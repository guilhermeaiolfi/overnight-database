<?php

declare(strict_types=1);

namespace ON\Database\Schema;

/**
 * Strongly-typed, ordered set of changes for an ALTER TABLE operation.
 */
final readonly class TableAlteration
{
	/**
	 * @param list<string> $dropForeignKeys
	 * @param list<string> $dropIndexes
	 * @param list<string> $dropColumns
	 * @param list<ColumnRename> $renameColumns
	 * @param list<ColumnSchema> $changeColumns
	 * @param list<ColumnSchema> $addColumns
	 * @param list<string> $previousPrimaryKey
	 * @param list<string> $newPrimaryKey
	 * @param list<IndexSchema> $addIndexes
	 * @param list<ForeignKeySchema> $addForeignKeys
	 */
	public function __construct(
		public string $table,
		public array $dropForeignKeys = [],
		public array $dropIndexes = [],
		public array $dropColumns = [],
		public array $renameColumns = [],
		public array $changeColumns = [],
		public array $addColumns = [],
		public bool $hasPrimaryKeyChange = false,
		public array $previousPrimaryKey = [],
		public array $newPrimaryKey = [],
		public array $addIndexes = [],
		public array $addForeignKeys = [],
	) {
	}

	public function isEmpty(): bool
	{
		return $this->dropForeignKeys === []
			&& $this->dropIndexes === []
			&& $this->dropColumns === []
			&& $this->renameColumns === []
			&& $this->changeColumns === []
			&& $this->addColumns === []
			&& ! $this->hasPrimaryKeyChange
			&& $this->addIndexes === []
			&& $this->addForeignKeys === [];
	}
}
