<?php

declare(strict_types=1);

namespace ON\Database;

/**
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 */
interface DatabasePlatformInterface
{
	public function family(): DatabaseFamily;

	public function nativeDriver(): mixed;
}
