<?php

declare(strict_types=1);

namespace ON\Database\Exception;

use ON\Database\DatabaseFamily;
use RuntimeException;

final class UnsupportedDialectException extends RuntimeException implements DatabaseException
{
	public static function forFamily(DatabaseFamily $family, ?string $feature = null): self
	{
		if ($feature !== null) {
			return new self(sprintf(
				'Feature "%s" is not supported by dialect "%s".',
				$feature,
				$family->value,
			));
		}

		return new self(sprintf('Dialect "%s" is not supported for this operation.', $family->value));
	}
}
