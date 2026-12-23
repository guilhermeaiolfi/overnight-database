<?php

declare(strict_types=1);

namespace ON\Database\Exception;

use LogicException;

/**
 * Thrown when an UPDATE or DELETE is attempted without any effective filter and without explicit ->all().
 */
final class UnsafeWriteException extends LogicException implements DatabaseException
{
	public static function missingFilter(string $operation, string $table): self
	{
		return new self(sprintf(
			'Refusing to execute %s on table "%s" without an effective WHERE condition. Add a filter or call ->all() explicitly.',
			strtoupper($operation),
			$table,
		));
	}
}
