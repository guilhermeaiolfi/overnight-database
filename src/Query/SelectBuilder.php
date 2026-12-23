<?php

declare(strict_types=1);

namespace ON\Database\Query;

use InvalidArgumentException;
use ON\Database\ConnectionInterface;
use ON\Database\Table;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expression\AliasedExpr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\RawExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\Sort\Sort;
use ON\Database\Sql\Dialect\DialectInterface;
use ON\Database\Sql\SqlFragment;
use ON\Database\Sql\SqlSelectCompiler;

final class SelectBuilder
{
	use TaggedWhereTrait;

	/** @var list<ValueExpressionInterface|AliasedExpr|string> */
	private array $columns = [];

	private bool $distinct = false;

	/** @var list<JoinClause> */
	private array $joins = [];

	/** @var list<ValueExpressionInterface> */
	private array $groupBy = [];

	private readonly ConditionList $having;

	/** @var list<Sort> */
	private array $orderBy = [];

	private ?int $limit = null;

	private ?int $offset = null;

	/**
	 * @param list<ValueExpressionInterface|AliasedExpr|string> $columns
	 */
	public function __construct(
		private readonly ConnectionInterface $connection,
		private readonly DialectInterface $dialect,
		private readonly string $table,
		private readonly ?string $alias = null,
		array $columns = [],
	) {
		$this->conditions = new ConditionList();
		$this->having = new ConditionList();
		$this->columns = $columns;
	}

	public function select(ValueExpressionInterface|AliasedExpr|string ...$columns): self
	{
		$this->columns = array_values($columns);

		return $this;
	}

	/**
	 * @param list<mixed> $parameters
	 */
	public function selectRaw(string $sql, array $parameters = []): self
	{
		$this->columns = [new RawExpr($sql, $parameters)];

		return $this;
	}

	public function distinct(bool $distinct = true): self
	{
		$this->distinct = $distinct;

		return $this;
	}

	public function join(Table|string $table, ConditionInterface $on, ?string $alias = null, string $type = 'INNER'): self
	{
		if ($table instanceof Table) {
			if ($alias !== null && $alias !== $table->alias()) {
				throw new InvalidArgumentException(sprintf(
					'Cannot pass external alias "%s" to join() for Table("%s") (current alias: %s). Alias the Table handle first (e.g. $table = $table->as(\'%s\')) before building the ON condition.',
					$alias,
					$table->name(),
					$table->alias() ?? 'none',
					$alias,
				));
			}

			$this->joins[] = new JoinClause(strtoupper($type), $table->name(), $on, $table->alias());

			return $this;
		}

		$this->joins[] = new JoinClause(strtoupper($type), $table, $on, $alias);

		return $this;
	}

	public function leftJoin(Table|string $table, ConditionInterface $on, ?string $alias = null): self
	{
		return $this->join($table, $on, $alias, 'LEFT');
	}

	public function groupBy(ValueExpressionInterface|string ...$expressions): self
	{
		foreach ($expressions as $expr) {
			$this->groupBy[] = is_string($expr) ? new ColumnExpr($expr) : $expr;
		}

		return $this;
	}

	public function having(ConditionInterface $condition): self
	{
		$this->having->add($condition);

		return $this;
	}

	public function havingConditions(): ConditionList
	{
		return $this->having;
	}

	public function orderBy(Sort|ValueExpressionInterface|string ...$sorts): self
	{
		foreach ($sorts as $sort) {
			if ($sort instanceof Sort) {
				$this->orderBy[] = $sort;
			} elseif ($sort instanceof ValueExpressionInterface) {
				$this->orderBy[] = new Sort($sort);
			} else {
				$this->orderBy[] = new Sort(new ColumnExpr($sort));
			}
		}

		return $this;
	}

	public function limit(?int $limit): self
	{
		if ($limit !== null && $limit < 0) {
			throw new InvalidArgumentException('LIMIT must be non-negative.');
		}
		$this->limit = $limit;

		return $this;
	}

	public function offset(?int $offset): self
	{
		if ($offset !== null && $offset < 0) {
			throw new InvalidArgumentException('OFFSET must be non-negative.');
		}
		$this->offset = $offset;

		return $this;
	}

	public function toSql(): SqlFragment
	{
		return $this->compiler()->compile($this);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function fetchAll(): array
	{
		$fragment = $this->toSql();

		return $this->connection->fetchAll($fragment->sql(), $fragment->parameters());
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function fetchOne(): ?array
	{
		$fragment = $this->toSql();

		return $this->connection->fetchOne($fragment->sql(), $fragment->parameters());
	}

	/**
	 * @return iterable<array<string, mixed>>
	 */
	public function iterate(): iterable
	{
		$fragment = $this->toSql();

		return $this->connection->iterate($fragment->sql(), $fragment->parameters());
	}

	public function exists(): bool
	{
		$fragment = $this->compiler()->compileExists($this);

		return $this->connection->fetchOne($fragment->sql(), $fragment->parameters()) !== null;
	}

	public function count(): int
	{
		$fragment = $this->compiler()->compileCount($this);
		$row = $this->connection->fetchOne($fragment->sql(), $fragment->parameters());
		if ($row === null) {
			return 0;
		}

		$value = $row['aggregate_count'] ?? array_values($row)[0] ?? 0;

		return is_numeric($value) ? (int) $value : 0;
	}

	public function getTable(): string
	{
		return $this->table;
	}

	public function getAlias(): ?string
	{
		return $this->alias;
	}

	/**
	 * @return list<ValueExpressionInterface|AliasedExpr|string>
	 */
	public function getColumns(): array
	{
		return $this->columns;
	}

	public function isDistinct(): bool
	{
		return $this->distinct;
	}

	/**
	 * @return list<JoinClause>
	 */
	public function getJoins(): array
	{
		return $this->joins;
	}

	/**
	 * @return list<ValueExpressionInterface>
	 */
	public function getGroupBy(): array
	{
		return $this->groupBy;
	}

	/**
	 * @return list<Sort>
	 */
	public function getOrderBy(): array
	{
		return $this->orderBy;
	}

	public function getLimit(): ?int
	{
		return $this->limit;
	}

	public function getOffset(): ?int
	{
		return $this->offset;
	}

	public function copy(): self
	{
		return $this->cloneForAggregate(clearOrder: false, clearLimitOffset: false);
	}

	/** @internal */
	public function cloneForAggregate(bool $clearOrder, bool $clearLimitOffset): self
	{
		$clone = new self(
			$this->connection,
			$this->dialect,
			$this->table,
			$this->alias,
			$this->columns,
		);
		$clone->distinct = $this->distinct;
		$clone->joins = $this->joins;
		$clone->groupBy = $this->groupBy;

		foreach ($this->conditions->getItems() as $item) {
			$clone->conditions->addItem($item);
		}
		foreach ($this->having->getItems() as $item) {
			$clone->having->addItem($item);
		}

		if (! $clearOrder) {
			$clone->orderBy = $this->orderBy;
		}
		if (! $clearLimitOffset) {
			$clone->limit = $this->limit;
			$clone->offset = $this->offset;
		}

		return $clone;
	}

	private function compiler(): SqlSelectCompiler
	{
		return new SqlSelectCompiler($this->dialect, $this->connection->tablePrefix());
	}
}
