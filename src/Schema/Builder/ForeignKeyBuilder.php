<?php

declare(strict_types=1);

namespace ON\Database\Schema\Builder;

use InvalidArgumentException;
use ON\Database\Exception\SchemaException;
use ON\Database\Schema\ForeignKeyAction;

/**
 * Fluent foreign key declaration used inside create() and alter().
 * Must end with add() or drop().
 */
final class ForeignKeyBuilder
{
	private ?string $referencedTable = null;

	/** @var non-empty-list<string> */
	private array $referencedColumns = ['id'];

	private ForeignKeyAction $onDelete = ForeignKeyAction::NO_ACTION;

	private ForeignKeyAction $onUpdate = ForeignKeyAction::NO_ACTION;

	private ?string $name = null;

	private ?string $action = null;

	/**
	 * @param non-empty-list<string> $columns
	 */
	public function __construct(
		public readonly array $columns,
		private readonly bool $isCreateMode,
	) {
	}

	/**
	 * @param string|non-empty-list<string> $referencedColumns
	 */
	public function references(string $table, string|array $referencedColumns = ['id']): self
	{
		$this->assertNotFinalized();
		if (trim($table) === '') {
			throw new InvalidArgumentException('Referenced table name cannot be empty.');
		}
		$this->referencedTable = $table;
		$this->referencedColumns = TableBlueprint::normalizeColumnList($referencedColumns, 'Foreign key referenced');

		return $this;
	}

	public function onDelete(ForeignKeyAction $action): self
	{
		$this->assertNotFinalized();
		$this->onDelete = $action;

		return $this;
	}

	public function onUpdate(ForeignKeyAction $action): self
	{
		$this->assertNotFinalized();
		$this->onUpdate = $action;

		return $this;
	}

	public function name(string $name): self
	{
		$this->assertNotFinalized();
		if (trim($name) === '') {
			throw new InvalidArgumentException('Foreign key name cannot be empty.');
		}
		$this->name = $name;

		return $this;
	}

	public function add(): void
	{
		$this->setAction('add');
		if ($this->referencedTable === null) {
			throw new SchemaException('Foreign key requires ->references($table, $columns) before calling add().');
		}
	}

	public function drop(): void
	{
		$this->setAction('drop');
		if ($this->isCreateMode) {
			throw new SchemaException('Cannot drop a foreign key inside create().');
		}
	}

	/** @internal */
	public function action(): ?string
	{
		return $this->action;
	}

	/** @internal */
	public function referencedTable(): string
	{
		if ($this->referencedTable === null) {
			throw new SchemaException('Foreign key has no referenced table.');
		}

		return $this->referencedTable;
	}

	/**
	 * @internal
	 * @return non-empty-list<string>
	 */
	public function referencedColumns(): array
	{
		return $this->referencedColumns;
	}

	/** @internal */
	public function deleteAction(): ForeignKeyAction
	{
		return $this->onDelete;
	}

	/** @internal */
	public function updateAction(): ForeignKeyAction
	{
		return $this->onUpdate;
	}

	/** @internal */
	public function explicitName(): ?string
	{
		return $this->name;
	}

	private function setAction(string $action): void
	{
		if ($this->action !== null) {
			throw new SchemaException(sprintf(
				'Foreign key already has action "%s"; cannot also call "%s()".',
				$this->action,
				$action,
			));
		}
		$this->action = $action;
	}

	private function assertNotFinalized(): void
	{
		if ($this->action !== null) {
			throw new SchemaException(sprintf(
				'Foreign key was already finalized with "%s()"; modifiers must be called before the terminal action.',
				$this->action,
			));
		}
	}
}
