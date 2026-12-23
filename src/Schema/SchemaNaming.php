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
		$dot = strrpos($table, '.');
		$name = self::tableName($table);
		if ($prefix === '' || str_starts_with($name, $prefix)) {
			return $table;
		}

		return ($dot === false ? '' : substr($table, 0, $dot + 1)) . $prefix . $name;
	}

	/** The table name used as a column qualifier when no alias was provided. */
	public static function tableName(string $qualifiedTable): string
	{
		$dot = strrpos($qualifiedTable, '.');

		return $dot === false ? $qualifiedTable : substr($qualifiedTable, $dot + 1);
	}

	/**
	 * @param list<string> $columns
	 */
	public static function indexName(string $table, array $columns, bool $unique = false): string
	{
		$suffix = $unique ? 'unique' : 'index';

		return self::boundedName(sprintf('%s_%s_%s', $table, implode('_', $columns), $suffix));
	}

	/**
	 * @param list<string> $columns
	 */
	public static function foreignKeyName(string $table, array $columns): string
	{
		return self::boundedName(sprintf('%s_%s_fk', $table, implode('_', $columns)));
	}

	/** Generated names must fit PostgreSQL's 63-byte limit and retain a distinguishing suffix. */
	private static function boundedName(string $name): string
	{
		if (strlen($name) <= 63) {
			return $name;
		}

		$prefix = substr($name, 0, 54);
		while ($prefix !== '' && preg_match('//u', $prefix) !== 1) {
			$prefix = substr($prefix, 0, -1);
		}

		return $prefix . '_' . substr(sha1($name), 0, 8);
	}
}
