<?php

declare(strict_types=1);

namespace ON\Database\Query\Write;

final readonly class WriteResult
{
	/**
	 * @param list<array<string, mixed>> $rows
	 */
	public function __construct(
		public int $affectedRows,
		public int|string|null $generatedId = null,
		public array $rows = [],
	) {
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function firstRow(): ?array
	{
		return $this->rows[0] ?? null;
	}
}
