<?php

declare(strict_types=1);

namespace ON\Database\Sql;

use ON\Database\ConnectionInterface;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteOperation;
use ON\Database\Query\Write\WriteResult;
use ON\Database\Sql\Dialect\DialectFactory;
use ON\Database\Sql\Dialect\DialectInterface;

/**
 * Single concrete write executor for INSERT, UPDATE, and DELETE commands.
 */
final readonly class SqlWriteExecutor
{
	private SqlWriteCompiler $compiler;

	public function __construct(
		private ConnectionInterface $connection,
		?DialectInterface $dialect = null,
	) {
		$this->compiler = new SqlWriteCompiler(
			$dialect ?? DialectFactory::forConnection($connection),
			$connection->tablePrefix(),
		);
	}

	public function compile(PersistenceCommand $command): SqlFragment
	{
		return $this->compiler->compile($command);
	}

	public function execute(PersistenceCommand $command): WriteResult
	{
		$fragment = $this->compiler->compile($command);

		if ($command->returning !== []) {
			$rows = $this->connection->fetchAll($fragment->sql(), $fragment->parameters());
			$generatedId = $command->operation === WriteOperation::INSERT
				? $this->extractGeneratedId($rows)
				: null;

			return new WriteResult(
				affectedRows: count($rows),
				generatedId: $generatedId,
				rows: $rows,
			);
		}

		$affected = $this->connection->execute($fragment->sql(), $fragment->parameters());
		$generatedId = null;

		if ($command->operation === WriteOperation::INSERT && $affected > 0) {
			$lastId = $this->connection->lastInsertId();
			if ($lastId !== false && $lastId !== '' && $lastId !== '0') {
				$generatedId = ctype_digit($lastId) ? (int) $lastId : $lastId;
			}
		}

		return new WriteResult(
			affectedRows: $affected,
			generatedId: $generatedId,
			rows: [],
		);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	private function extractGeneratedId(array $rows): int|string|null
	{
		if ($rows === []) {
			return null;
		}

		$first = $rows[0];
		if (isset($first['id']) && (is_int($first['id']) || is_string($first['id']))) {
			return $first['id'];
		}

		$lastId = $this->connection->lastInsertId();
		if ($lastId !== false && $lastId !== '' && $lastId !== '0') {
			return ctype_digit($lastId) ? (int) $lastId : $lastId;
		}

		return null;
	}
}
