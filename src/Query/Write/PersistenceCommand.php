<?php

declare(strict_types=1);

namespace ON\Database\Query\Write;

use InvalidArgumentException;
use ON\Database\Database;
use ON\Database\Query\Condition\ConditionList;

/**
 * Immutable concrete persistence command (INSERT, UPDATE, DELETE) executed by SqlWriteExecutor.
 */
final readonly class PersistenceCommand implements WriteCommand
{
	public ConditionList $conditions;

	/**
	 * @param array<string, mixed> $values
	 * @param list<string> $returning
	 * @param list<string>|null $conflictColumns
	 */
	private function __construct(
		public WriteOperation $operation,
		public string $table,
		public array $values = [],
		?ConditionList $conditions = null,
		public bool $all = false,
		public array $returning = [],
		public ?array $conflictColumns = null,
		public ?string $generatedIdColumn = null,
		public ?WriteIdentity $identity = null,
	) {
		if (trim($table) === '') {
			throw new InvalidArgumentException('Table name cannot be empty.');
		}

		$this->conditions = $conditions !== null ? $conditions->cloneList() : new ConditionList();
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<string> $returning
	 * @param list<string>|null $conflictColumns
	 * @param string|null $generatedIdColumn Physical identity column, or null to skip identity lookup.
	 */
	public static function insert(
		string $table,
		array $values,
		array $returning = [],
		?array $conflictColumns = null,
		?string $generatedIdColumn = 'id',
	): self {
		if ($values === []) {
			throw new InvalidArgumentException('INSERT requires at least one column value.');
		}

		return new self(
			operation: WriteOperation::INSERT,
			table: $table,
			values: $values,
			returning: $returning,
			conflictColumns: $conflictColumns,
			generatedIdColumn: $generatedIdColumn,
		);
	}

	/**
	 * @param list<string> $returning
	 * @param string|null $generatedIdColumn Physical identity column, or null to skip identity lookup.
	 */
	public static function insertDefaults(
		string $table,
		array $returning = [],
		?string $generatedIdColumn = 'id',
	): self {
		return new self(WriteOperation::INSERT, $table, returning: $returning, generatedIdColumn: $generatedIdColumn);
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<string> $returning
	 */
	public static function update(
		string $table,
		array $values,
		?ConditionList $conditions = null,
		bool $all = false,
		array $returning = [],
	): self {
		if ($values === []) {
			throw new InvalidArgumentException('UPDATE requires at least one column value.');
		}

		return new self(
			operation: WriteOperation::UPDATE,
			table: $table,
			values: $values,
			conditions: $conditions,
			all: $all,
			returning: $returning,
		);
	}

	/**
	 * @param list<string> $returning
	 */
	public static function delete(
		string $table,
		?ConditionList $conditions = null,
		bool $all = false,
		array $returning = [],
	): self {
		return new self(
			operation: WriteOperation::DELETE,
			table: $table,
			conditions: $conditions,
			all: $all,
			returning: $returning,
		);
	}

	/** Supply trusted schema metadata without changing the projection or filters. */
	public function withIdentity(WriteIdentity $identity): self
	{
		return new self(
			$this->operation, $this->table, $this->values, $this->conditions, $this->all,
			$this->returning, $this->conflictColumns, $this->generatedIdColumn, $identity,
		);
	}

	/** @deprecated Use ordinary execute(), optionally supplying withIdentity(). */
	public function readBackBy(string ...$columns): UpdateReadback
	{
		return new UpdateReadback($this, array_values($columns));
	}

	/** @internal */
	public function executeOn(Database $database): WriteResult
	{
		return $database->writeExecutor()->execute($this);
	}
}
