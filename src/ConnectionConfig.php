<?php

declare(strict_types=1);

namespace ON\Database;

/**
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 */
final readonly class ConnectionConfig
{
	/**
	 * @param array<int, mixed> $options
	 */
	public function __construct(
		public string $dsn,
		public ?string $username = null,
		public ?string $password = null,
		public array $options = [],
		public string $tablePrefix = '',
		public ?bool $insertReturning = null,
	) {
	}

	public static function sqliteMemory(string $tablePrefix = ''): self
	{
		return new self(dsn: 'sqlite::memory:', tablePrefix: $tablePrefix);
	}
}
