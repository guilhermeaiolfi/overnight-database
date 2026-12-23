<?php

declare(strict_types=1);

namespace ON\Database\Sql\Dialect;

use ON\Database\Sql\SqlFragment;

abstract class AbstractDialect implements DialectInterface
{
	public function quoteQualified(string ...$identifiers): string
	{
		return implode('.', array_map($this->quoteIdentifier(...), $identifiers));
	}

	public function compileLimitOffset(?int $limit, ?int $offset): SqlFragment
	{
		if ($limit === null && $offset === null) {
			return SqlFragment::raw('');
		}

		$parts = [];
		$params = [];

		if ($limit !== null) {
			$parts[] = 'LIMIT ?';
			$params[] = $limit;
		} elseif ($offset !== null) {
			// Standard fallback when OFFSET is set without LIMIT
			$parts[] = 'LIMIT -1';
		}

		if ($offset !== null) {
			$parts[] = 'OFFSET ?';
			$params[] = $offset;
		}

		return SqlFragment::withParameters(implode(' ', $parts), $params);
	}

	public function usesOutputClause(): bool
	{
		return false;
	}
}
