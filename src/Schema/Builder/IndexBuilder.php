<?php

declare(strict_types=1);

namespace ON\Database\Schema\Builder;

use InvalidArgumentException;
use ON\Database\Exception\SchemaException;

/**
 * Fluent index declaration used inside create() and alter().
 * Must end with add() or drop().
 */
final class IndexBuilder
{
	private bool $unique = false;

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

	public function unique(bool $unique = true): self
	{
		$this->assertNotFinalized();
		$this->unique = $unique;

		return $this;
	}

	public function name(string $name): self
	{
		$this->assertNotFinalized();
		if (trim($name) === '') {
			throw new InvalidArgumentException('Index name cannot be empty.');
		}
		$this->name = $name;

		return $this;
	}

	public function add(): void
	{
		$this->setAction('add');
	}

	public function drop(): void
	{
		$this->setAction('drop');
		if ($this->isCreateMode) {
			throw new SchemaException('Cannot drop an index inside create().');
		}
	}

	/** @internal */
	public function action(): ?string
	{
		return $this->action;
	}

	/** @internal */
	public function isUnique(): bool
	{
		return $this->unique;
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
				'Index already has action "%s"; cannot also call "%s()".',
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
				'Index was already finalized with "%s()"; modifiers must be called before the terminal action.',
				$this->action,
			));
		}
	}
}
