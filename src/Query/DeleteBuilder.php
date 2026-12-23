<?php

declare(strict_types=1);

namespace ON\Database\Query;

use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteResult;
use ON\Database\Sql\SqlFragment;
use ON\Database\Sql\SqlWriteExecutor;

final class DeleteBuilder
{
	use TaggedWhereTrait;

	private bool $allowAll = false;

	/** @var list<string> */
	private array $returning = [];

	public function __construct(
		private readonly SqlWriteExecutor $executor,
		private readonly string $table,
	) {
		$this->conditions = new ConditionList();
	}

	/**
	 * Explicitly authorize deleting all rows when no WHERE filter is active.
	 */
	public function all(): self
	{
		$this->allowAll = true;

		return $this;
	}

	public function returning(string ...$columns): self
	{
		$this->returning = array_values($columns);

		return $this;
	}

	public function toCommand(): PersistenceCommand
	{
		return PersistenceCommand::delete(
			table: $this->table,
			conditions: $this->conditions,
			all: $this->allowAll,
			returning: $this->returning,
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
