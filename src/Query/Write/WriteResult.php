<?php

declare(strict_types=1);

namespace ON\Database\Query\Write;

final readonly class WriteResult
{
	/**
	 * @param list<array<string, mixed>> $rows
	 * @param int|null $matchedRows Matching rows when the executor tracks them separately.
	 */
	public function __construct(
		public int $affectedRows,
		public int|string|null $generatedId = null,
		public array $rows = [],
		public ?int $matchedRows = null,
		public bool $recovered = false,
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
