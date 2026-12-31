<?php

declare(strict_types=1);

namespace ON\Database\Pdo;

use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\UniqueConstraintViolation;
use PDO;
use PDOException;

/** @internal */
final readonly class PostgresDriver extends Driver
{
	protected function __construct(PDO $pdo, ?string $version)
	{
		$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
		parent::__construct(DatabaseFamily::PostgreSQL, $version);
	}

	public function queryException(PDOException $error, string $sql, array $parameters): QueryExecutionException
	{
		return ($error->errorInfo[0] ?? $error->getCode()) === '23505'
			? new UniqueConstraintViolation(self::message($error, $sql), $sql, $parameters, $error)
			: parent::queryException($error, $sql, $parameters);
	}
}
