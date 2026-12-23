<?php

declare(strict_types=1);

namespace ON\Database\Schema;

final readonly class ColumnRename
{
	public function __construct(
		public string $from,
		public string $to,
		public ?ColumnSchema $definition = null,
	) {
	}
}
