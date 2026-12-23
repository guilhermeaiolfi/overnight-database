<?php

declare(strict_types=1);

namespace ON\Database\Schema\Ddl;

use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedDialectException;
use ON\Database\Schema\ColumnSchema;
use ON\Database\Schema\TableAlteration;
use ON\Database\Schema\TableSchema;

final class SqliteDdlCompiler extends AbstractDdlCompiler
{
	public function compileCreate(TableSchema $table, bool $ifNotExists = false): DdlPlan
	{
		$this->assertNoTableStorageOptions($table);
		$statements = [];

		$singleAutoIncPk = count($table->primaryKey) === 1
			&& isset($table->columns[$table->primaryKey[0]])
			&& $table->columns[$table->primaryKey[0]]->autoIncrement;

		$definitions = [];
		foreach ($table->columns as $column) {
			$this->assertNoColumnStorageOrPositionOptions($column);
			$isInlinePk = $singleAutoIncPk && $table->primaryKey[0] === $column->name;
			$definitions[] = $this->compileColumnDefinition($column, $isInlinePk);
		}

		if ($table->primaryKey !== [] && ! $singleAutoIncPk) {
			$definitions[] = sprintf('PRIMARY KEY (%s)', $this->quoteList($table->primaryKey));
		}

		foreach ($table->foreignKeys as $fk) {
			$definitions[] = $this->compileForeignKeyClause($fk);
		}

		$statements[] = new DdlStatement(sprintf(
			'CREATE TABLE %s%s (%s)',
			$ifNotExists ? 'IF NOT EXISTS ' : '',
			$this->quote($table->name),
			implode(', ', $definitions),
		));

		foreach ($table->indexes as $index) {
			$statements[] = new DdlStatement(sprintf(
				'CREATE %sINDEX %s%s ON %s (%s)',
				$index->unique ? 'UNIQUE ' : '',
				$ifNotExists ? 'IF NOT EXISTS ' : '',
				$this->quote($index->name),
				$this->quote($table->name),
				$this->quoteList($index->columns),
			));
		}

		return new DdlPlan($statements);
	}

	public function compileAlter(TableAlteration $alteration): DdlPlan
	{
		if ($alteration->dropForeignKeys !== []) {
			throw UnsupportedDialectException::forFamily(DatabaseFamily::Sqlite, 'DROP FOREIGN KEY via ALTER TABLE');
		}
		if ($alteration->changeColumns !== []) {
			throw UnsupportedDialectException::forFamily(DatabaseFamily::Sqlite, 'ALTER COLUMN');
		}
		if ($alteration->hasPrimaryKeyChange) {
			throw UnsupportedDialectException::forFamily(DatabaseFamily::Sqlite, 'CHANGE PRIMARY KEY via ALTER TABLE');
		}
		if ($alteration->addForeignKeys !== []) {
			throw UnsupportedDialectException::forFamily(DatabaseFamily::Sqlite, 'ADD FOREIGN KEY via ALTER TABLE');
		}

		$statements = [];
		$quotedTable = $this->quote($alteration->table);

		foreach ($alteration->dropIndexes as $indexName) {
			$statements[] = new DdlStatement(sprintf('DROP INDEX %s', $this->quote($indexName)), destructive: true);
		}

		foreach ($alteration->dropColumns as $column) {
			$statements[] = new DdlStatement(sprintf('ALTER TABLE %s DROP COLUMN %s', $quotedTable, $this->quote($column)), destructive: true);
		}

		foreach ($alteration->renameColumns as $rename) {
			if ($rename->definition !== null) {
				throw UnsupportedDialectException::forFamily(DatabaseFamily::Sqlite, 'RENAME COLUMN with type/definition change');
			}
			$statements[] = new DdlStatement(sprintf(
				'ALTER TABLE %s RENAME COLUMN %s TO %s',
				$quotedTable,
				$this->quote($rename->from),
				$this->quote($rename->to),
			));
		}

		foreach ($alteration->addColumns as $column) {
			$this->assertNoColumnStorageOrPositionOptions($column);
			$statements[] = new DdlStatement(sprintf(
				'ALTER TABLE %s ADD COLUMN %s',
				$quotedTable,
				$this->compileColumnDefinition($column, false),
			));
		}

		foreach ($alteration->addIndexes as $index) {
			$statements[] = new DdlStatement(sprintf(
				'CREATE %sINDEX %s ON %s (%s)',
				$index->unique ? 'UNIQUE ' : '',
				$this->quote($index->name),
				$quotedTable,
				$this->quoteList($index->columns),
			));
		}

		return new DdlPlan($statements);
	}

	private function compileColumnDefinition(ColumnSchema $column, bool $inlineAutoIncPk): string
	{
		if ($inlineAutoIncPk) {
			return sprintf('%s INTEGER PRIMARY KEY AUTOINCREMENT', $this->quote($column->name));
		}

		if ($column->autoIncrement) {
			throw UnsupportedDialectException::forFamily(
				DatabaseFamily::Sqlite,
				'AUTO_INCREMENT outside a single-column PRIMARY KEY',
			);
		}

		$parts = [
			$this->quote($column->name),
			$this->compileColumnType($column),
			$column->nullable ? 'NULL' : 'NOT NULL',
		];

		if ($column->hasDefault) {
			$parts[] = 'DEFAULT ' . $this->formatDefault($column->default);
		}

		return implode(' ', $parts);
	}
}
