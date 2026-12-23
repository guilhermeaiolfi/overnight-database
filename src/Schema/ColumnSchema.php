<?php

declare(strict_types=1);

namespace ON\Database\Schema;

final readonly class ColumnSchema
{
	public function __construct(
		public string $name,
		public ?StorageType $storageType = null,
		public ?string $rawType = null,
		public bool $nullable = false,
		public bool $hasDefault = false,
		public mixed $default = null,
		public bool $autoIncrement = false,
		public ?string $charset = null,
		public ?string $collation = null,
		public ?string $after = null,
		public bool $first = false,
	) {
	}
}
