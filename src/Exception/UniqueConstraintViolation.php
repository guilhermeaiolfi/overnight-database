<?php

declare(strict_types=1);

namespace ON\Database\Exception;

use Throwable;

/** A duplicate key reported by the driver, with its physical origin when available. */
final class UniqueConstraintViolation extends QueryExecutionException
{
	/**
	 * @param list<mixed> $parameters
	 * @param list<string> $columns
	 */
	public function __construct(
		string $message,
		string $sql,
		array $parameters = [],
		?Throwable $previous = null,
		public readonly ?string $table = null,
		public readonly array $columns = [],
	) {
		parent::__construct($message, $sql, $parameters, $previous);
	}
}
