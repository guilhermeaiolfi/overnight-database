<?php

declare(strict_types=1);

namespace ON\Database\Pdo;

use ON\Database\ConnectionConfig;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\UniqueConstraintViolation;
use PDO;
use PDOException;

/** @internal Both MySQL and MariaDB use pdo_mysql. */
final readonly class MySqlDriver extends Driver
{
	protected function __construct(PDO $pdo, ?string $version)
	{
		$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
		parent::__construct(stripos($version ?? '', 'MariaDB') === false ? DatabaseFamily::MySQL : DatabaseFamily::MariaDB, $version);
	}

	public function reportsMatchedRows(PDO $pdo, ConnectionConfig $config): bool
	{
		// A persistent handle can reuse a connection opened with different flags.
		return ($config->options[PDO::MYSQL_ATTR_FOUND_ROWS] ?? false) === true
			&& $pdo->getAttribute(PDO::ATTR_PERSISTENT) === false;
	}

	public function queryException(PDOException $error, string $sql, array $parameters): QueryExecutionException
	{
		if (($error->errorInfo[1] ?? null) !== 1062) {
			return parent::queryException($error, $sql, $parameters);
		}

		// MariaDB and older MySQL report only the index name, which may itself contain dots.
		$table = null;
		if ($this->family->is(DatabaseFamily::MySQL) && version_compare($this->serverVersion ?? '0', '8.0.19', '>=')
			&& preg_match("/ for key '([^'.]+)\\.[^']+'$/D", $error->errorInfo[2] ?? '', $parts)) {
			$table = $parts[1];
		}

		return new UniqueConstraintViolation(self::message($error, $sql), $sql, $parameters, $error, $table);
	}
}
