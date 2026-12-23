<?php

declare(strict_types=1);

namespace ON\Database\Exception;

use RuntimeException;
use Throwable;

final class QueryExecutionException extends RuntimeException implements DatabaseException
{
	/**
	 * @param list<mixed> $parameters
	 */
	public function __construct(
		string $message,
		public readonly string $sql,
		public readonly array $parameters = [],
		?Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}
}
