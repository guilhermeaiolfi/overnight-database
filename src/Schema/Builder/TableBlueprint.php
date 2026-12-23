<?php

declare(strict_types=1);

namespace ON\Database\Schema\Builder;

use InvalidArgumentException;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\SchemaException;
use ON\Database\Schema\ForeignKeySchema;
use ON\Database\Schema\IndexSchema;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Schema\TableAlteration;
use ON\Database\Schema\TableSchema;

/**
 * Single unified blueprint for both CREATE TABLE and ALTER TABLE declarations.
 */
final class TableBlueprint
{
	/** @var list<ColumnBuilder> */
	private array $columns = [];

	/** @var list<IndexBuilder> */
	private array $indexes = [];

	/** @var list<string> */
	private array $dropIndexNames = [];

	/** @var list<ForeignKeyBuilder> */
	private array $foreignKeys = [];

	/** @var list<string> */
	private array $dropForeignKeyNames = [];

	private bool $hasPrimaryKey = false;

	/** @var list<string> */
	private array $primaryKey = [];

	private ?string $engine = null;

	private ?string $charset = null;

	private ?string $collation = null;

	public function __construct(
		private readonly string $tableName,
		private readonly bool $isCreateMode,
		private readonly string $tablePrefix = '',
		private readonly ?DatabaseFamily $family = null,
	) {
		if (trim($tableName) === '') {
			throw new InvalidArgumentException('Table name cannot be empty.');
		}
	}

	public static function forCreate(string $tableName, string $tablePrefix = '', ?DatabaseFamily $family = null): self
	{
		return new self($tableName, true, $tablePrefix, $family);
	}

	public static function forAlter(string $tableName, string $tablePrefix = '', ?DatabaseFamily $family = null): self
	{
		return new self($tableName, false, $tablePrefix, $family);
	}

	/**
	 * Runs $callback only when building for a matching DatabaseFamily.
	 *
	 * @param DatabaseFamily|list<DatabaseFamily> $families
	 * @param callable(self): void $callback
	 */
	public function forFamily(DatabaseFamily|array $families, callable $callback): self
	{
		if ($this->family === null) {
			return $this;
		}

		$matches = is_array($families)
			? in_array($this->family, $families, true)
			: $this->family === $families;

		if ($matches) {
			$callback($this);
		}

		return $this;
	}

	public function column(string $name): ColumnBuilder
	{
		$builder = new ColumnBuilder($name, $this->isCreateMode);
		$this->columns[] = $builder;

		return $builder;
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 */
	public function index(string|array $columns): IndexBuilder
	{
		$builder = new IndexBuilder(
			self::normalizeColumnList($columns, 'Index'),
			$this->isCreateMode,
		);
		$this->indexes[] = $builder;

		return $builder;
	}

	public function dropIndex(string $name): self
	{
		if ($this->isCreateMode) {
			throw new SchemaException('Cannot drop an index inside create().');
		}
		if (trim($name) === '') {
			throw new InvalidArgumentException('Index name cannot be empty.');
		}
		$this->dropIndexNames[] = $name;

		return $this;
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 */
	public function foreignKey(string|array $columns): ForeignKeyBuilder
	{
		$builder = new ForeignKeyBuilder(
			self::normalizeColumnList($columns, 'Foreign key'),
			$this->isCreateMode,
		);
		$this->foreignKeys[] = $builder;

		return $builder;
	}

	public function dropForeignKey(string $name): self
	{
		if ($this->isCreateMode) {
			throw new SchemaException('Cannot drop a foreign key inside create().');
		}
		if (trim($name) === '') {
			throw new InvalidArgumentException('Foreign key name cannot be empty.');
		}
		$this->dropForeignKeyNames[] = $name;

		return $this;
	}

	/**
	 * @param string|list<string> $columns
	 */
	public function primaryKey(string|array $columns): self
	{
		$this->hasPrimaryKey = true;
		$this->primaryKey = is_string($columns) ? [$columns] : $columns;

		return $this;
	}

	public function engine(string $engine): self
	{
		$this->assertCreateOnlyOption('engine');
		$this->engine = $engine;

		return $this;
	}

	public function charset(string $charset): self
	{
		$this->assertCreateOnlyOption('charset');
		$this->charset = $charset;

		return $this;
	}

	public function collation(string $collation): self
	{
		$this->assertCreateOnlyOption('collation');
		$this->collation = $collation;

		return $this;
	}

	/**
	 * Returns true only when an ALTER needs existing table metadata (dropping by column list or changing PK).
	 */
	public function needsExistingMetadata(): bool
	{
		if ($this->isCreateMode) {
			return false;
		}

		if ($this->hasPrimaryKey) {
			return true;
		}

		foreach ($this->indexes as $index) {
			if ($index->action() === 'drop' && $index->explicitName() === null) {
				return true;
			}
		}

		foreach ($this->foreignKeys as $fk) {
			if ($fk->action() === 'drop' && $fk->explicitName() === null) {
				return true;
			}
		}

		return false;
	}

	public function toTableSchema(): TableSchema
	{
		if (! $this->isCreateMode) {
			throw new SchemaException('toTableSchema() is only valid for create blueprints.');
		}

		$this->assertAllFinalized();

		$qualifiedName = SchemaNaming::qualifyTable($this->tableName, $this->tablePrefix);
		$columns = [];
		$inlinePrimary = [];
		$indexes = [];

		foreach ($this->columns as $col) {
			if (isset($columns[$col->name])) {
				throw new SchemaException(sprintf(
					'Duplicate column definition "%s" in create() for table "%s".',
					$col->name,
					$this->tableName,
				));
			}

			$columns[$col->name] = $col->toColumnSchema();
			if ($col->isPrimary()) {
				$inlinePrimary[] = $col->name;
			}
			foreach ($this->buildInlineIndexes($qualifiedName, $col) as $idx) {
				$indexes[] = $idx;
			}
		}

		if ($this->hasPrimaryKey && $inlinePrimary !== []) {
			throw new SchemaException(sprintf(
				'Cannot combine inline column->primary() with explicit primaryKey() on table "%s".',
				$this->tableName,
			));
		}

		foreach ($this->indexes as $index) {
			$indexes[] = $this->buildIndexSchema($qualifiedName, $index);
		}

		$foreignKeys = [];
		foreach ($this->foreignKeys as $fk) {
			$foreignKeys[] = $this->buildForeignKeySchema($qualifiedName, $fk);
		}

		return new TableSchema(
			name: $qualifiedName,
			columns: $columns,
			primaryKey: $this->hasPrimaryKey ? $this->primaryKey : $inlinePrimary,
			indexes: $indexes,
			foreignKeys: $foreignKeys,
			engine: $this->engine,
			charset: $this->charset,
			collation: $this->collation,
		);
	}

	public function toAlteration(?TableSchema $existingTable = null): TableAlteration
	{
		if ($this->isCreateMode) {
			throw new SchemaException('toAlteration() is only valid for alter blueprints.');
		}

		$this->assertAllFinalized();

		$qualifiedName = SchemaNaming::qualifyTable($this->tableName, $this->tablePrefix);
		$dropForeignKeys = $this->dropForeignKeyNames;
		$dropIndexes = $this->dropIndexNames;
		$dropColumns = [];
		$renameColumns = [];
		$changeColumns = [];
		$addColumns = [];
		$addedColumnNames = [];
		$addIndexes = [];
		$addForeignKeys = [];

		foreach ($this->columns as $col) {
			$action = $col->action();
			if ($action === 'add') {
				if (isset($addedColumnNames[$col->name])) {
					throw new SchemaException(sprintf(
						'Duplicate column add "%s" in alter() for table "%s".',
						$col->name,
						$this->tableName,
					));
				}
				$addedColumnNames[$col->name] = true;
				$addColumns[] = $col->toColumnSchema();
				foreach ($this->buildInlineIndexes($qualifiedName, $col) as $idx) {
					$addIndexes[] = $idx;
				}
			} elseif ($action === 'change') {
				$changeColumns[] = $col->toColumnSchema();
			} elseif ($action === 'rename') {
				$renameColumns[] = $col->toColumnRename();
			} elseif ($action === 'drop') {
				$dropColumns[] = $col->name;
			}
		}

		foreach ($this->indexes as $index) {
			if ($index->action() === 'add') {
				$addIndexes[] = $this->buildIndexSchema($qualifiedName, $index);
				continue;
			}

			if ($index->explicitName() !== null) {
				$dropIndexes[] = $index->explicitName();
				continue;
			}

			$found = $existingTable?->findIndexOn($index->columns, $index->isUnique());
			if ($found === null && $existingTable !== null) {
				throw new SchemaException(sprintf(
					'Index on (%s) was not found on table "%s".',
					implode(', ', $index->columns),
					$qualifiedName,
				));
			}
			$dropIndexes[] = $found->name ?? SchemaNaming::indexName($qualifiedName, $index->columns, $index->isUnique());
		}

		foreach ($this->foreignKeys as $fk) {
			if ($fk->action() === 'add') {
				$addForeignKeys[] = $this->buildForeignKeySchema($qualifiedName, $fk);
				continue;
			}

			if ($fk->explicitName() !== null) {
				$dropForeignKeys[] = $fk->explicitName();
				continue;
			}

			$found = $existingTable?->findForeignKeyOn($fk->columns);
			$dropForeignKeys[] = $found->name ?? SchemaNaming::foreignKeyName($qualifiedName, $fk->columns);
		}

		return new TableAlteration(
			table: $qualifiedName,
			dropForeignKeys: $dropForeignKeys,
			dropIndexes: $dropIndexes,
			dropColumns: $dropColumns,
			renameColumns: $renameColumns,
			changeColumns: $changeColumns,
			addColumns: $addColumns,
			hasPrimaryKeyChange: $this->hasPrimaryKey,
			previousPrimaryKey: $existingTable->primaryKey ?? [],
			newPrimaryKey: $this->primaryKey,
			addIndexes: $addIndexes,
			addForeignKeys: $addForeignKeys,
		);
	}

	/**
	 * @internal
	 * @param string|list<string> $columns
	 * @return non-empty-list<string>
	 */
	public static function normalizeColumnList(string|array $columns, string $label): array
	{
		$list = is_string($columns) ? [$columns] : $columns;
		if ($list === []) {
			throw new InvalidArgumentException(sprintf('%s requires at least one column.', $label));
		}

		return $list;
	}

	/**
	 * @return list<IndexSchema>
	 */
	private function buildInlineIndexes(string $qualifiedTable, ColumnBuilder $col): array
	{
		$built = [];
		foreach ($col->inlineIndexes() as $idx) {
			$autoNamed = $idx['name'] === null;
			$idxName = $idx['name'] ?? SchemaNaming::indexName($qualifiedTable, [$col->name], $idx['unique']);
			$built[] = new IndexSchema($idxName, [$col->name], $idx['unique'], $autoNamed);
		}

		return $built;
	}

	private function buildIndexSchema(string $qualifiedTable, IndexBuilder $index): IndexSchema
	{
		$autoNamed = $index->explicitName() === null;
		$idxName = $index->explicitName() ?? SchemaNaming::indexName($qualifiedTable, $index->columns, $index->isUnique());

		return new IndexSchema($idxName, $index->columns, $index->isUnique(), $autoNamed);
	}

	private function buildForeignKeySchema(string $qualifiedTable, ForeignKeyBuilder $fk): ForeignKeySchema
	{
		$fkName = $fk->explicitName() ?? SchemaNaming::foreignKeyName($qualifiedTable, $fk->columns);

		return new ForeignKeySchema(
			name: $fkName,
			columns: $fk->columns,
			referencedTable: SchemaNaming::qualifyTable($fk->referencedTable(), $this->tablePrefix),
			referencedColumns: $fk->referencedColumns(),
			onDelete: $fk->deleteAction(),
			onUpdate: $fk->updateAction(),
		);
	}

	private function assertAllFinalized(): void
	{
		foreach ($this->columns as $col) {
			if ($col->action() === null) {
				throw new SchemaException(sprintf(
					'Column "%s" was declared without a terminal action; call add(), change(), rename(), or drop().',
					$col->name,
				));
			}
		}

		foreach ($this->indexes as $index) {
			if ($index->action() === null) {
				throw new SchemaException(sprintf(
					'Index on (%s) was declared without a terminal action; call add() or drop().',
					implode(', ', $index->columns),
				));
			}
		}

		foreach ($this->foreignKeys as $fk) {
			if ($fk->action() === null) {
				throw new SchemaException(sprintf(
					'Foreign key on (%s) was declared without a terminal action; call add() or drop().',
					implode(', ', $fk->columns),
				));
			}
		}
	}

	private function assertCreateOnlyOption(string $option): void
	{
		if (! $this->isCreateMode) {
			throw new SchemaException(sprintf('Table option "%s" is only supported in create().', $option));
		}
	}
}
