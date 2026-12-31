<?php

declare(strict_types=1);

namespace ON\Database\Schema\Builder;

use Closure;
use InvalidArgumentException;
use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\SchemaException;
use ON\Database\Schema\Ddl\DdlCompilerInterface;
use ON\Database\Schema\Ddl\DdlPlan;
use ON\Database\Schema\Introspector\SchemaIntrospectorInterface;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Schema\TableSchema;

/**
 * Single table-scoped handle for schema inspection and DDL actions:
 *   $schema->table('users')->create(...)
 *   $schema->table('users')->createIfNotExists(...)
 *   $schema->table('users')->alter(...)
 *   $schema->table('users')->rename('members')
 *   $schema->table('users')->drop(ifExists: true)
 *   $schema->table('users')->exists()
 *   $schema->table('users')->inspect()
 */
final readonly class SchemaTable
{
	public function __construct(
		private ConnectionInterface $connection,
		private DdlCompilerInterface $compiler,
		private SchemaIntrospectorInterface $introspector,
		private string $name,
		private ?Closure $onChange = null,
	) {
		if (trim($name) === '') {
			throw new InvalidArgumentException('Table name cannot be empty.');
		}
	}

	public function name(): string
	{
		return $this->name;
	}

	public function qualifiedName(): string
	{
		return SchemaNaming::qualifyTable($this->name, $this->connection->tablePrefix());
	}

	public function exists(): bool
	{
		return $this->introspector->tableExists($this->connection, $this->qualifiedName());
	}

	public function inspect(): ?TableSchema
	{
		return $this->introspector->introspectTable($this->connection, $this->qualifiedName());
	}

	public function hasColumn(string $column): bool
	{
		return $this->inspect()?->hasColumn($column) ?? false;
	}

	public function hasIndex(string $name): bool
	{
		return $this->inspect()?->hasIndex($name) ?? false;
	}

	public function hasForeignKey(string $name): bool
	{
		return $this->inspect()?->hasForeignKey($name) ?? false;
	}

	public function hasPrimaryKey(): bool
	{
		return $this->inspect()?->hasPrimaryKey() ?? false;
	}

	/**
	 * @param callable(TableBlueprint): void $define
	 */
	public function create(callable $define): DdlPlan
	{
		$blueprint = TableBlueprint::forCreate(
			$this->name,
			$this->connection->tablePrefix(),
			$this->connection->family(),
		);
		$define($blueprint);

		return $this->applyPlan($this->compiler->compileCreate($blueprint->toTableSchema(), ifNotExists: false));
	}

	/**
	 * Creates the table only if it does not already exist; skips existing tables without reconciling them.
	 *
	 * @param callable(TableBlueprint): void $define
	 */
	public function createIfNotExists(callable $define): DdlPlan
	{
		if ($this->exists()) {
			return new DdlPlan();
		}

		$blueprint = TableBlueprint::forCreate(
			$this->name,
			$this->connection->tablePrefix(),
			$this->connection->family(),
		);
		$define($blueprint);

		return $this->applyPlan($this->compiler->compileCreate($blueprint->toTableSchema(), ifNotExists: true));
	}

	/**
	 * @param callable(TableBlueprint): void $alter
	 */
	public function alter(callable $alter): DdlPlan
	{
		$qualified = $this->qualifiedName();
		if (! $this->exists()) {
			throw new SchemaException(sprintf('Cannot alter missing table "%s".', $qualified));
		}

		$blueprint = TableBlueprint::forAlter(
			$this->name,
			$this->connection->tablePrefix(),
			$this->connection->family(),
		);
		$alter($blueprint);

		// Only introspect full table schema when an operation requires existing metadata
		$existing = $blueprint->needsExistingMetadata() ? $this->inspect() : null;
		$alteration = $blueprint->toAlteration($existing);

		if ($alteration->isEmpty()) {
			return new DdlPlan();
		}

		return $this->applyPlan($this->compiler->compileAlter($alteration));
	}

	public function rename(string $newName): DdlPlan
	{
		if (trim($newName) === '') {
			throw new InvalidArgumentException('New table name cannot be empty.');
		}

		$qualifiedTo = SchemaNaming::qualifyTable($newName, $this->connection->tablePrefix());

		return $this->applyPlan($this->compiler->compileRename($this->qualifiedName(), $qualifiedTo));
	}

	public function drop(bool $ifExists = false): DdlPlan
	{
		$qualified = $this->qualifiedName();

		if (! $this->exists()) {
			if ($ifExists) {
				return new DdlPlan();
			}

			throw new SchemaException(sprintf('Cannot drop missing table "%s".', $qualified));
		}

		return $this->applyPlan($this->compiler->compileDrop($qualified, $ifExists));
	}

	private function applyPlan(DdlPlan $plan): DdlPlan
	{
		if ($plan->isEmpty()) {
			return $plan;
		}

		if ($this->connection->family()->is(DatabaseFamily::MySQL, DatabaseFamily::MariaDB) && $this->connection->isInTransaction() === true) {
			throw new SchemaException(
				'Cannot execute DDL inside an active MySQL/MariaDB transaction because DDL causes an implicit commit.',
			);
		}

		$this->onChange?->__invoke();
		foreach ($plan->statements as $statement) {
			$this->connection->execute($statement->sql);
		}

		return $plan;
	}
}
