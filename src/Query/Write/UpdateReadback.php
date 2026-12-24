<?php

declare(strict_types=1);

namespace ON\Database\Query\Write;

use Closure;
use InvalidArgumentException;
use ON\Database\Database;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Sql\ReturningExecutor;

/** A multi-statement UPDATE returning the stored values after immediate triggers. */
final readonly class UpdateReadback implements WriteCommand
{
	/** @var non-empty-list<string> */
	public array $key;

	/**
	 * @param list<string> $key Physical columns of one stable, non-null unique key.
	 * @param (Closure(): ConditionList)|null $postconditions
	 */
	public function __construct(
		public PersistenceCommand $update,
		array $key,
		private ?Closure $postconditions = null,
	) {
		if ($update->operation !== WriteOperation::UPDATE || $update->returning === []) {
			throw new InvalidArgumentException('Readback requires an UPDATE with a returning projection.');
		}
		if ($key === [] || in_array('*', $key, true)) {
			throw new InvalidArgumentException('Readback requires a list of unique key columns.');
		}
		foreach ([...$key, ...$update->returning] as $column) {
			if (trim($column) === '') {
				throw new InvalidArgumentException('Readback requires physical column names.');
			}
		}
		$this->key = $key;
	}

	/**
	 * Require every stored row to satisfy these conditions after the UPDATE.
	 * A factory runs once, after the write, only if there are keys to verify.
	 *
	 * @param ConditionList|(Closure(): ConditionList) $conditions
	 */
	public function requiring(ConditionList|Closure $conditions): self
	{
		if ($this->postconditions !== null) {
			throw new InvalidArgumentException('Readback conditions have already been supplied.');
		}
		if ($conditions instanceof ConditionList) {
			$snapshot = $conditions->cloneList();
			$conditions = static fn (): ConditionList => $snapshot;
		}

		return new self($this->update, $this->key, $conditions);
	}

	/** @internal */
	public function postconditions(): ?ConditionList
	{
		if ($this->postconditions === null) {
			return null;
		}
		$conditions = ($this->postconditions)();
		if ($conditions->isEmpty()) {
			throw new InvalidArgumentException('Expected non-empty readback conditions.');
		}

		return $conditions;
	}

	public function executeOn(Database $database): WriteResult
	{
		return (new ReturningExecutor(
			$database->connection(), $database->dialect(), $database->writeExecutor(), $this->key, $this,
		))->execute($this->update);
	}
}
