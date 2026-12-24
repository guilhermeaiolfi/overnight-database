<?php

declare(strict_types=1);

namespace ON\Database;

use InvalidArgumentException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\DeleteBuilder;
use ON\Database\Query\FilteredTable;
use ON\Database\Query\Expression\AliasedExpr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\InsertBuilder;
use ON\Database\Query\SelectBuilder;
use ON\Database\Query\UpdateBuilder;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Sql\Dialect\DialectInterface;
use ON\Database\Sql\SqlWriteExecutor;

/**
 * Physical table handle exposing column expressions ($table->id, $table->field($name))
 * and fluent query/write builders.
 */
final readonly class Table
{
	public function __construct(
		private ConnectionInterface $connection,
		private DialectInterface $dialect,
		private SqlWriteExecutor $writeExecutor,
		private string $name,
		private ?string $alias = null,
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

	public function alias(): ?string
	{
		return $this->alias;
	}

	public function as(string $alias): self
	{
		return new self($this->connection, $this->dialect, $this->writeExecutor, $this->name, $alias);
	}

	public function __get(string $column): ColumnExpr
	{
		return $this->field($column);
	}

	public function field(string $column): ColumnExpr
	{
		return new ColumnExpr($column, $this->alias ?? SchemaNaming::tableName($this->qualifiedName()));
	}

	public function where(string|ConditionInterface $column, mixed $value = null): FilteredTable
	{
		if (func_num_args() !== (is_string($column) ? 2 : 1)) {
			throw new InvalidArgumentException('Pass a condition or a column and its value.');
		}

		return new FilteredTable($this, is_string($column) ? $this->field($column)->eq($value) : $column);
	}

	public function select(ValueExpressionInterface|AliasedExpr|string ...$columns): SelectBuilder
	{
		return new SelectBuilder(
			$this->connection,
			$this->dialect,
			$this->name,
			$this->alias,
			array_values($columns),
		);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public function insert(array $values = []): InsertBuilder
	{
		$this->assertUnaliasedForWrite('INSERT');

		return new InsertBuilder($this->writeExecutor, $this->name, $values);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public function update(array $values = []): UpdateBuilder
	{
		$this->assertUnaliasedForWrite('UPDATE');

		return new UpdateBuilder($this->writeExecutor, $this->name, $values);
	}

	public function delete(): DeleteBuilder
	{
		$this->assertUnaliasedForWrite('DELETE');

		return new DeleteBuilder($this->writeExecutor, $this->name);
	}

	private function assertUnaliasedForWrite(string $operation): void
	{
		if ($this->alias !== null) {
			throw new UnsupportedOperationException(sprintf(
				'Table aliases ("%s") are only supported for SELECT queries; use an unaliased Table handle for %s on "%s".',
				$this->alias,
				$operation,
				$this->name,
			));
		}
	}
}
