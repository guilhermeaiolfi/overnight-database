<?php

declare(strict_types=1);

namespace ON\Database\Schema\Ddl;

final readonly class DdlStatement
{
	public function __construct(
		public string $sql,
		public bool $destructive = false,
	) {
	}
}
