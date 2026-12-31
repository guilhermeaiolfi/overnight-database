<?php

declare(strict_types=1);

namespace ON\Database\Pdo;

use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\UniqueConstraintViolation;
use PDO;
use PDOException;
use PDOStatement;

/** @internal */
final readonly class SqliteDriver extends Driver
{
	public function bindBoolean(PDOStatement $statement, int $position, bool $value): void
	{
		$statement->bindValue($position, (int) $value, PDO::PARAM_INT);
	}

	public function queryException(PDOException $error, string $sql, array $parameters): QueryExecutionException
	{
		$detail = $error->errorInfo[2] ?? '';
		if (($error->errorInfo[1] ?? null) !== 19 || ! str_starts_with($detail, 'UNIQUE constraint failed: ')) {
			return parent::queryException($error, $sql, $parameters);
		}

		// Expression indexes supply an index name instead of a list of table.column pairs.
		$table = null;
		$columns = [];
		if (preg_match("/^UNIQUE constraint failed: (?!index ')([^.]+)\\.(.+)$/D", $detail, $parts)) {
			$table = $parts[1];
			$columns = explode(', ' . $table . '.', $parts[2]);
		}

		return new UniqueConstraintViolation(self::message($error, $sql), $sql, $parameters, $error, $table, $columns);
	}
}
