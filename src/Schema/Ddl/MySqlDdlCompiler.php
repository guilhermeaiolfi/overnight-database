<?php

declare(strict_types=1);

namespace ON\Database\Schema\Ddl;

use ON\Database\Schema\ColumnSchema;
use ON\Database\Schema\TableAlteration;
use ON\Database\Schema\TableSchema;

final class MySqlDdlCompiler extends AbstractDdlCompiler
{
	public function compileCreate(TableSchema $table, bool $ifNotExists = false): DdlPlan
	{
		$definitions = [];

		foreach ($table->columns as $column) {
			$definitions[] = $this->compileColumnDefinition($column);
		}

		if ($table->primaryKey !== []) {
			$definitions[] = sprintf('PRIMARY KEY (%s)', $this->quoteList($table->primaryKey));
		}

		foreach ($table->indexes as $index) {
			$definitions[] = sprintf(
				'%sINDEX %s (%s)',
				$index->unique ? 'UNIQUE ' : '',
				$this->quote($index->name),
				$this->quoteList($index->columns),
			);
		}

		foreach ($table->foreignKeys as $fk) {
			$definitions[] = $this->compileForeignKeyClause($fk);
		}

		$options = [];
		if ($table->engine !== null) {
			$options[] = 'ENGINE=' . $table->engine;
		}
		if ($table->charset !== null) {
			$options[] = 'DEFAULT CHARACTER SET ' . $table->charset;
		}
		if ($table->collation !== null) {
			$options[] = 'COLLATE ' . $table->collation;
		}

		$optionsSql = $options !== [] ? ' ' . implode(' ', $options) : '';

		return new DdlPlan([
			new DdlStatement(sprintf(
				'CREATE TABLE %s%s (%s)%s',
				$ifNotExists ? 'IF NOT EXISTS ' : '',
				$this->quote($table->name),
				implode(', ', $definitions),
				$optionsSql,
			)),
		]);
	}

	public function compileAlter(TableAlteration $alteration): DdlPlan
	{
		$statements = [];
		$quotedTable = $this->quote($alteration->table);

		foreach ($alteration->dropForeignKeys as $fkName) {
			$statements[] = new DdlStatement(
				sprintf('ALTER TABLE %s DROP FOREIGN KEY %s', $quotedTable, $this->quote($fkName)),
				destructive: true,
			);
		}

		foreach ($alteration->dropIndexes as $indexName) {
			$statements[] = new DdlStatement(
				sprintf('ALTER TABLE %s DROP INDEX %s', $quotedTable, $this->quote($indexName)),
				destructive: true,
			);
		}

		foreach ($alteration->dropColumns as $column) {
			$statements[] = new DdlStatement(
				sprintf('ALTER TABLE %s DROP COLUMN %s', $quotedTable, $this->quote($column)),
				destructive: true,
			);
		}

		foreach ($alteration->renameColumns as $rename) {
			if ($rename->definition !== null) {
				$statements[] = new DdlStatement(sprintf(
					'ALTER TABLE %s CHANGE COLUMN %s %s%s',
					$quotedTable,
					$this->quote($rename->from),
					$this->compileColumnDefinition($rename->definition),
					$this->compileColumnPosition($rename->definition),
				));
			} else {
				$statements[] = new DdlStatement(sprintf(
					'ALTER TABLE %s RENAME COLUMN %s TO %s',
					$quotedTable,
					$this->quote($rename->from),
					$this->quote($rename->to),
				));
			}
		}

		foreach ($alteration->changeColumns as $column) {
			$statements[] = new DdlStatement(sprintf(
				'ALTER TABLE %s MODIFY COLUMN %s%s',
				$quotedTable,
				$this->compileColumnDefinition($column),
				$this->compileColumnPosition($column),
			));
		}

		foreach ($alteration->addColumns as $column) {
			$statements[] = new DdlStatement(sprintf(
				'ALTER TABLE %s ADD COLUMN %s%s',
				$quotedTable,
				$this->compileColumnDefinition($column),
				$this->compileColumnPosition($column),
			));
		}

		if ($alteration->hasPrimaryKeyChange) {
			if ($alteration->previousPrimaryKey !== []) {
				$statements[] = new DdlStatement(
					sprintf('ALTER TABLE %s DROP PRIMARY KEY', $quotedTable),
					destructive: true,
				);
			}
			if ($alteration->newPrimaryKey !== []) {
				$statements[] = new DdlStatement(sprintf(
					'ALTER TABLE %s ADD PRIMARY KEY (%s)',
					$quotedTable,
					$this->quoteList($alteration->newPrimaryKey),
				));
			}
		}

		foreach ($alteration->addIndexes as $index) {
			$statements[] = new DdlStatement(sprintf(
				'ALTER TABLE %s ADD %sINDEX %s (%s)',
				$quotedTable,
				$index->unique ? 'UNIQUE ' : '',
				$this->quote($index->name),
				$this->quoteList($index->columns),
			));
		}

		foreach ($alteration->addForeignKeys as $fk) {
			$statements[] = new DdlStatement(sprintf(
				'ALTER TABLE %s ADD %s',
				$quotedTable,
				$this->compileForeignKeyClause($fk),
			));
		}

		return new DdlPlan($statements);
	}

	public function compileRename(string $from, string $to): DdlPlan
	{
		return new DdlPlan([
			new DdlStatement(sprintf('RENAME TABLE %s TO %s', $this->quote($from), $this->quote($to))),
		]);
	}

	private function compileColumnDefinition(ColumnSchema $column): string
	{
		$parts = [
			$this->quote($column->name),
			$this->compileColumnType($column),
		];

		if ($column->charset !== null) {
			$parts[] = 'CHARACTER SET ' . $column->charset;
		}
		if ($column->collation !== null) {
			$parts[] = 'COLLATE ' . $column->collation;
		}

		$parts[] = $column->nullable ? 'NULL' : 'NOT NULL';

		if ($column->hasDefault) {
			$parts[] = 'DEFAULT ' . $this->formatDefault($column->default);
		}

		if ($column->autoIncrement) {
			$parts[] = 'AUTO_INCREMENT';
		}

		return implode(' ', $parts);
	}

	private function compileColumnPosition(ColumnSchema $column): string
	{
		if ($column->first) {
			return ' FIRST';
		}

		if ($column->after !== null) {
			return ' AFTER ' . $this->quote($column->after);
		}

		return '';
	}
}
