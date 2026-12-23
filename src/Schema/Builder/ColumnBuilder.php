<?php

declare(strict_types=1);

namespace ON\Database\Schema\Builder;

use InvalidArgumentException;
use ON\Database\Exception\SchemaException;
use ON\Database\Schema\ColumnRename;
use ON\Database\Schema\ColumnSchema;
use ON\Database\Schema\StorageType;

/**
 * Unified fluent column builder used inside both create() and alter().
 * Every declared column must end with exactly one terminal action: add(), change(), rename(), or drop().
 */
final class ColumnBuilder
{
	private ?StorageType $storageType = null;

	private ?string $rawType = null;

	private bool $nullable = false;

	private bool $hasDefault = false;

	private mixed $default = null;

	private bool $autoIncrement = false;

	private bool $unsigned = false;

	private ?string $charset = null;

	private ?string $collation = null;

	private ?string $after = null;

	private bool $first = false;

	private bool $primary = false;

	/** @var list<array{unique: bool, name: ?string}> */
	private array $inlineIndexes = [];

	private bool $hasDefinitionModifiers = false;

	private ?string $action = null;

	private ?string $renameTo = null;

	public function __construct(
		public readonly string $name,
		private readonly bool $isCreateMode,
	) {
		if (trim($name) === '') {
			throw new InvalidArgumentException('Column name cannot be empty.');
		}
	}

	// --- Types ---

	public function type(StorageType $type): self
	{
		$this->assertNotFinalized();
		$this->storageType = $type;
		$this->rawType = null;

		return $this;
	}

	public function raw(string $sqlType): self
	{
		$this->assertNotFinalized();
		$trimmed = trim($sqlType);
		if ($trimmed === '') {
			throw new InvalidArgumentException(sprintf('Column "%s" requires a non-empty raw SQL type.', $this->name));
		}
		$this->storageType = null;
		$this->rawType = $trimmed;

		return $this;
	}

	public function int(): self
	{
		return $this->type(StorageType::int());
	}

	public function bigint(): self
	{
		return $this->type(StorageType::bigint());
	}

	public function float(): self
	{
		return $this->type(StorageType::float());
	}

	public function decimal(int $precision = 10, int $scale = 2, bool $unsigned = false): self
	{
		return $this->type(StorageType::decimal($precision, $scale, $unsigned));
	}

	public function bool(): self
	{
		return $this->type(StorageType::bool());
	}

	public function string(?int $length = 255): self
	{
		return $this->type(StorageType::string($length));
	}

	public function text(): self
	{
		return $this->type(StorageType::text());
	}

	public function binary(?int $length = null): self
	{
		return $this->type(StorageType::binary($length));
	}

	public function date(): self
	{
		return $this->type(StorageType::date());
	}

	public function datetime(?int $precision = null): self
	{
		return $this->type(StorageType::datetime($precision));
	}

	public function time(?int $precision = null): self
	{
		return $this->type(StorageType::time($precision));
	}

	public function json(): self
	{
		return $this->type(StorageType::json());
	}

	public function uuid(): self
	{
		return $this->type(StorageType::uuid());
	}

	// --- Modifiers ---

	public function nullable(bool $nullable = true): self
	{
		$this->assertNotFinalized();
		$this->nullable = $nullable;
		$this->hasDefinitionModifiers = true;

		return $this;
	}

	public function default(mixed $value): self
	{
		$this->assertNotFinalized();
		$this->hasDefault = true;
		$this->default = $value;
		$this->hasDefinitionModifiers = true;

		return $this;
	}

	public function noDefault(): self
	{
		$this->assertNotFinalized();
		$this->hasDefault = false;
		$this->default = null;
		$this->hasDefinitionModifiers = true;

		return $this;
	}

	public function autoIncrement(bool $autoIncrement = true): self
	{
		$this->assertNotFinalized();
		$this->autoIncrement = $autoIncrement;
		$this->hasDefinitionModifiers = true;

		return $this;
	}

	public function unsigned(bool $unsigned = true): self
	{
		$this->assertNotFinalized();
		$this->unsigned = $unsigned;
		$this->hasDefinitionModifiers = true;

		return $this;
	}

	public function primary(): self
	{
		$this->assertNotFinalized();
		if (! $this->isCreateMode) {
			throw new SchemaException(sprintf(
				'Inline primary() on column "%s" is only supported in create(); use $t->primaryKey(...) explicitly in alter().',
				$this->name,
			));
		}
		$this->primary = true;

		return $this;
	}

	public function index(?string $name = null, bool $unique = false): self
	{
		$this->assertNotFinalized();
		$this->inlineIndexes[] = ['unique' => $unique, 'name' => $name];

		return $this;
	}

	public function unique(?string $name = null): self
	{
		return $this->index($name, true);
	}

	public function charset(string $charset): self
	{
		$this->assertNotFinalized();
		$this->charset = $charset;
		$this->hasDefinitionModifiers = true;

		return $this;
	}

	public function collation(string $collation): self
	{
		$this->assertNotFinalized();
		$this->collation = $collation;
		$this->hasDefinitionModifiers = true;

		return $this;
	}

	public function after(string $column): self
	{
		$this->assertNotFinalized();
		if ($this->isCreateMode) {
			throw new SchemaException(sprintf(
				'Column "%s" positioning (after) is only supported in alter(), not create().',
				$this->name,
			));
		}
		if (trim($column) === '') {
			throw new InvalidArgumentException('Column name for after() cannot be empty.');
		}
		$this->after = $column;
		$this->first = false;
		$this->hasDefinitionModifiers = true;

		return $this;
	}

	public function first(): self
	{
		$this->assertNotFinalized();
		if ($this->isCreateMode) {
			throw new SchemaException(sprintf(
				'Column "%s" positioning (first) is only supported in alter(), not create().',
				$this->name,
			));
		}
		$this->first = true;
		$this->after = null;
		$this->hasDefinitionModifiers = true;

		return $this;
	}

	// --- Terminal Actions ---

	public function add(): void
	{
		$this->setAction('add');
		if (! $this->hasType()) {
			throw new SchemaException(sprintf(
				'Column "%s" requires a type before calling add() (e.g. ->string(150)->add() or ->raw(\'FLOAT\')->add()).',
				$this->name,
			));
		}
	}

	public function change(): void
	{
		$this->setAction('change');
		if ($this->isCreateMode) {
			throw new SchemaException(sprintf('Column "%s" cannot call change() inside create().', $this->name));
		}
		if (! $this->hasType()) {
			throw new SchemaException(sprintf(
				'Column "%s" requires a full type before calling change().',
				$this->name,
			));
		}
		if ($this->inlineIndexes !== []) {
			throw new SchemaException(sprintf(
				'Inline index()/unique() on column "%s" is not supported with change(); use $t->index(...)->add() explicitly.',
				$this->name,
			));
		}
	}

	public function rename(string $to): void
	{
		$this->setAction('rename');
		if ($this->isCreateMode) {
			throw new SchemaException(sprintf('Column "%s" cannot call rename() inside create().', $this->name));
		}
		$trimmed = trim($to);
		if ($trimmed === '') {
			throw new InvalidArgumentException(sprintf('New column name for rename() on "%s" cannot be empty.', $this->name));
		}
		if ($this->inlineIndexes !== []) {
			throw new SchemaException(sprintf(
				'Inline index()/unique() on column "%s" is not supported with rename(); use $t->index(...)->add() explicitly.',
				$this->name,
			));
		}
		if (! $this->hasType() && $this->hasDefinitionModifiers) {
			throw new SchemaException(sprintf(
				'Column "%s" rename("%s") cannot apply modifiers without a full column type; specify the type before rename().',
				$this->name,
				$trimmed,
			));
		}
		$this->renameTo = $trimmed;
	}

	public function drop(): void
	{
		$this->setAction('drop');
		if ($this->isCreateMode) {
			throw new SchemaException(sprintf('Column "%s" cannot call drop() inside create().', $this->name));
		}
		if ($this->hasType() || $this->hasDefinitionModifiers || $this->inlineIndexes !== [] || $this->primary) {
			throw new SchemaException(sprintf(
				'Column "%s" drop() cannot be combined with a type, modifiers, or indexes.',
				$this->name,
			));
		}
	}

	// --- Inspection for TableBlueprint ---

	/** @internal */
	public function action(): ?string
	{
		return $this->action;
	}

	/** @internal */
	public function isPrimary(): bool
	{
		return $this->primary;
	}

	/**
	 * @internal
	 * @return list<array{unique: bool, name: ?string}>
	 */
	public function inlineIndexes(): array
	{
		return $this->inlineIndexes;
	}

	/** @internal */
	public function toColumnSchema(?string $overrideName = null): ColumnSchema
	{
		if ($this->unsigned && $this->rawType !== null) {
			throw new SchemaException(sprintf(
				'Column "%s" cannot combine unsigned() with raw() type; include UNSIGNED in the raw SQL type.',
				$this->name,
			));
		}

		$storageType = $this->storageType !== null && $this->unsigned
			? $this->storageType->withUnsigned(true)
			: $this->storageType;

		return new ColumnSchema(
			name: $overrideName ?? $this->name,
			storageType: $storageType,
			rawType: $this->rawType,
			nullable: $this->nullable,
			hasDefault: $this->hasDefault,
			default: $this->default,
			autoIncrement: $this->autoIncrement,
			charset: $this->charset,
			collation: $this->collation,
			after: $this->after,
			first: $this->first,
		);
	}

	/** @internal */
	public function toColumnRename(): ColumnRename
	{
		if ($this->renameTo === null) {
			throw new SchemaException(sprintf('Column "%s" is not a rename action.', $this->name));
		}

		$definition = $this->hasType() ? $this->toColumnSchema($this->renameTo) : null;

		return new ColumnRename($this->name, $this->renameTo, $definition);
	}

	private function hasType(): bool
	{
		return $this->storageType !== null || $this->rawType !== null;
	}

	private function setAction(string $action): void
	{
		if ($this->action !== null) {
			throw new SchemaException(sprintf(
				'Column "%s" already has action "%s"; cannot also call "%s()".',
				$this->name,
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
				'Column "%s" was already finalized with "%s()"; modifiers must be called before the terminal action.',
				$this->name,
				$this->action,
			));
		}
	}
}
