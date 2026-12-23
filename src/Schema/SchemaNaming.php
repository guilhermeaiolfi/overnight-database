<?php

declare(strict_types=1);

namespace ON\Database\Schema;

/**
 * Deterministic table prefixing and constraint naming helpers.
 *
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 */
final class SchemaNaming
{
	public static function qualifyTable(string $table, string $prefix = ''): string
	{
		if ($prefix === '' || str_starts_with($table, $prefix)) {
			return $table;
		}

		return $prefix . $table;
	}

	/**
	 * @param list<string> $columns
	 */
	public static function indexName(string $table, array $columns, bool $unique = false): string
	{
		$suffix = $unique ? 'unique' : 'index';

		return sprintf('%s_%s_%s', $table, implode('_', $columns), $suffix);
	}

	/**
	 * @param list<string> $columns
	 */
	public static function foreignKeyName(string $table, array $columns): string
	{
		return sprintf('%s_%s_fk', $table, implode('_', $columns));
	}
}
