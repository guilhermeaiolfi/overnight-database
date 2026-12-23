<?php

declare(strict_types=1);

namespace ON\Database\Schema;

final readonly class IndexSchema
{
	/**
	 * @param non-empty-list<string> $columns
	 */
	public function __construct(
		public string $name,
		public array $columns,
		public bool $unique = false,
		public bool $autoNamed = false,
	) {
	}
}
