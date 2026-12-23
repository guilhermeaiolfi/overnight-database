<?php

declare(strict_types=1);

namespace ON\Database\Schema\Ddl;

final readonly class DdlPlan
{
	/**
	 * @param list<DdlStatement> $statements
	 * @param list<string> $warnings
	 */
	public function __construct(
		public array $statements = [],
		public array $warnings = [],
	) {
	}

	public function isEmpty(): bool
	{
		return $this->statements === [];
	}

	/**
	 * @return list<string>
	 */
	public function sqlStatements(): array
	{
		return array_map(
			static fn (DdlStatement $stmt): string => $stmt->sql,
			$this->statements,
		);
	}
}
