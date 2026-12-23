<?php

declare(strict_types=1);

namespace ON\Database\Query;

use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteResult;
use ON\Database\Sql\SqlFragment;
use ON\Database\Sql\SqlWriteExecutor;

final class InsertBuilder
{
	/** @var list<string> */
	private array $returning = [];

	/** @var list<string>|null */
	private ?array $conflictColumns = null;

	/**
	 * @param array<string, mixed> $values
	 */
	public function __construct(
		private readonly SqlWriteExecutor $executor,
		private readonly string $table,
		private array $values = [],
	) {
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public function values(array $values): self
	{
		$this->values = $values;

		return $this;
	}

	public function returning(string ...$columns): self
	{
		$this->returning = array_values($columns);

		return $this;
	}

	/**
	 * @param list<string> $columns
	 */
	public function ignoreConflictOn(array $columns = []): self
	{
		$this->conflictColumns = $columns;

		return $this;
	}

	public function toCommand(): PersistenceCommand
	{
		return PersistenceCommand::insert(
			table: $this->table,
			values: $this->values,
			returning: $this->returning,
			conflictColumns: $this->conflictColumns,
		);
	}

	public function toSql(): SqlFragment
	{
		return $this->executor->compile($this->toCommand());
	}

	public function execute(): WriteResult
	{
		return $this->executor->execute($this->toCommand());
	}
}
