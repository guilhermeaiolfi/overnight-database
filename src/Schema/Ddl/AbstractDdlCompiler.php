<?php

declare(strict_types=1);

namespace ON\Database\Schema\Ddl;

use ON\Database\Exception\SchemaException;
use ON\Database\Exception\UnsupportedDialectException;
use ON\Database\Schema\ColumnSchema;
use ON\Database\Schema\ForeignKeyAction;
use ON\Database\Schema\ForeignKeySchema;
use ON\Database\Schema\TableSchema;
use ON\Database\Sql\Dialect\DialectInterface;

abstract class AbstractDdlCompiler implements DdlCompilerInterface
{
	public function __construct(
		protected readonly DialectInterface $dialect,
	) {
	}

	public function compileRename(string $from, string $to): DdlPlan
	{
		return new DdlPlan([
			new DdlStatement(sprintf('ALTER TABLE %s RENAME TO %s', $this->quote($from), $this->quote($to))),
		]);
	}

	public function compileDrop(string $table, bool $ifExists = false): DdlPlan
	{
		return new DdlPlan([
			new DdlStatement(
				sprintf('DROP TABLE %s%s', $ifExists ? 'IF EXISTS ' : '', $this->quote($table)),
				destructive: true,
			),
		]);
	}

	protected function quote(string $identifier): string
	{
		return $this->dialect->quoteIdentifier($identifier);
	}

	/**
	 * @param list<string> $identifiers
	 */
	protected function quoteList(array $identifiers): string
	{
		return implode(', ', array_map($this->quote(...), $identifiers));
	}

	protected function compileForeignKeyClause(ForeignKeySchema $fk): string
	{
		$clause = sprintf(
			'CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s)',
			$this->quote($fk->name),
			$this->quoteList($fk->columns),
			$this->quote($fk->referencedTable),
			$this->quoteList($fk->referencedColumns),
		);

		if ($fk->onDelete !== ForeignKeyAction::NO_ACTION) {
			$clause .= ' ON DELETE ' . $fk->onDelete->value;
		}
		if ($fk->onUpdate !== ForeignKeyAction::NO_ACTION) {
			$clause .= ' ON UPDATE ' . $fk->onUpdate->value;
		}

		return $clause;
	}

	protected function assertNoTableStorageOptions(TableSchema $table): void
	{
		$family = $this->dialect->family();
		if ($table->engine !== null) {
			throw UnsupportedDialectException::forFamily($family, 'table engine');
		}
		if ($table->charset !== null) {
			throw UnsupportedDialectException::forFamily($family, 'table charset');
		}
		if ($table->collation !== null) {
			throw UnsupportedDialectException::forFamily($family, 'table collation');
		}
	}

	protected function assertNoColumnStorageOrPositionOptions(ColumnSchema $column): void
	{
		$family = $this->dialect->family();
		if ($column->charset !== null) {
			throw UnsupportedDialectException::forFamily($family, 'column charset');
		}
		if ($column->collation !== null) {
			throw UnsupportedDialectException::forFamily($family, 'column collation');
		}
		if ($column->after !== null || $column->first) {
			throw UnsupportedDialectException::forFamily($family, 'column positioning (FIRST/AFTER)');
		}
	}

	protected function compileColumnType(ColumnSchema $column): string
	{
		if ($column->rawType !== null) {
			return $column->rawType;
		}

		if ($column->storageType !== null) {
			return $this->dialect->compileStorageType($column->storageType);
		}

		throw new SchemaException(sprintf('Column "%s" has neither a StorageType nor a raw SQL type.', $column->name));
	}

	protected function formatDefault(mixed $value): string
	{
		if ($value === null) {
			return 'NULL';
		}

		if (is_bool($value)) {
			return $this->formatBooleanDefault($value);
		}

		if (is_int($value) || is_float($value)) {
			return (string) $value;
		}

		if (is_string($value)) {
			return "'" . str_replace("'", "''", $value) . "'";
		}

		throw new SchemaException(sprintf('Unsupported default value type "%s".', get_debug_type($value)));
	}

	protected function formatBooleanDefault(bool $value): string
	{
		return $value ? '1' : '0';
	}
}
