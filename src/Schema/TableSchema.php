<?php

declare(strict_types=1);

namespace ON\Database\Schema;

final readonly class TableSchema
{
	/**
	 * @param array<string, ColumnSchema> $columns
	 * @param list<string> $primaryKey
	 * @param list<IndexSchema> $indexes
	 * @param list<ForeignKeySchema> $foreignKeys
	 */
	public function __construct(
		public string $name,
		public array $columns = [],
		public array $primaryKey = [],
		public array $indexes = [],
		public array $foreignKeys = [],
		public ?string $engine = null,
		public ?string $charset = null,
		public ?string $collation = null,
	) {
	}

	public function hasColumn(string $name): bool
	{
		return isset($this->columns[$name]);
	}

	public function getColumn(string $name): ?ColumnSchema
	{
		return $this->columns[$name] ?? null;
	}

	public function hasIndex(string $name): bool
	{
		foreach ($this->indexes as $index) {
			if ($index->name === $name) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param non-empty-list<string> $columns
	 */
	public function findIndexOn(array $columns, ?bool $unique = null): ?IndexSchema
	{
		foreach ($this->indexes as $index) {
			if ($index->columns === $columns && ($unique === null || $index->unique === $unique)) {
				return $index;
			}
		}

		return null;
	}

	public function hasForeignKey(string $name): bool
	{
		foreach ($this->foreignKeys as $fk) {
			if ($fk->name === $name) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param non-empty-list<string> $columns
	 */
	public function findForeignKeyOn(array $columns): ?ForeignKeySchema
	{
		foreach ($this->foreignKeys as $fk) {
			if ($fk->columns === $columns) {
				return $fk;
			}
		}

		return null;
	}

	public function hasPrimaryKey(): bool
	{
		return $this->primaryKey !== [];
	}
}
