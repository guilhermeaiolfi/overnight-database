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
	 */
	public static function insert(
		string $table,
		array $values,
		array $returning = [],
		?array $conflictColumns = null,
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
		);
	}

	/**
	 * @param list<string> $returning
	 */
	public static function insertDefaults(
		string $table,
		array $returning = [],
	): self {
		return new self(WriteOperation::INSERT, $table, returning: $returning);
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

	/** Supply a stable UPDATE or DELETE key without changing the projection or filters. */
	public function withIdentity(WriteIdentity $identity): self
	{
		if ($this->operation === WriteOperation::INSERT) {
			throw new InvalidArgumentException('INSERT readback uses the table definition.');
		}

		return new self(
			$this->operation, $this->table, $this->values, $this->conditions, $this->all,
			$this->returning, $this->conflictColumns, $identity,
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
