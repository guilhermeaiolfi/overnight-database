<?php

declare(strict_types=1);

namespace ON\Database\Exception;

use RuntimeException;
use Throwable;

final class TransactionException extends RuntimeException implements DatabaseException
{
	public function __construct(
		string $message = '',
		int $code = 0,
		?Throwable $previous = null,
		public readonly ?Throwable $rollbackFailure = null,
		public readonly bool $indeterminate = false,
	) {
		parent::__construct($message, $code, $previous);
	}
}
