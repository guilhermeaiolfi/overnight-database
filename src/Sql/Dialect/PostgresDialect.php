<?php

declare(strict_types=1);

namespace ON\Database\Sql\Dialect;

use ON\Database\DatabaseFamily;
use ON\Database\Schema\StorageType;
use ON\Database\Schema\StorageTypeKind;
use ON\Database\Sql\SqlFragment;

final class PostgresDialect extends AbstractDialect
{
	public function family(): DatabaseFamily
	{
		return DatabaseFamily::PostgreSQL;
	}

	public function supportsSelectForUpdate(): bool
	{
		return true;
	}

	public function quoteIdentifier(string $identifier): string
	{
		return '"' . str_replace('"', '""', $identifier) . '"';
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
		}

		if ($offset !== null) {
			$parts[] = 'OFFSET ?';
			$params[] = $offset;
		}

		return SqlFragment::withParameters(implode(' ', $parts), $params);
	}

	public function supportsInsertReturning(): bool
	{
		return true;
	}

	public function supportsUpdateReturning(): bool
	{
		return true;
	}

	public function supportsDeleteReturning(): bool
	{
		return true;
	}

	public function supportsOnConflictDoNothing(): bool
	{
		return true;
	}

	public function compileStorageType(StorageType $type): string
	{
		return match ($type->kind) {
			StorageTypeKind::INT => 'INTEGER',
			StorageTypeKind::BIGINT => 'BIGINT',
			StorageTypeKind::FLOAT => 'DOUBLE PRECISION',
			StorageTypeKind::DECIMAL => $this->decimalType($type, 'NUMERIC', 'NUMERIC'),
			StorageTypeKind::BOOL => 'BOOLEAN',
			StorageTypeKind::STRING => $type->length !== null ? sprintf('VARCHAR(%d)', $type->length) : 'TEXT',
			StorageTypeKind::TEXT => 'TEXT',
			StorageTypeKind::BINARY => 'BYTEA',
			StorageTypeKind::DATE => 'DATE',
			StorageTypeKind::DATETIME => $type->precision !== null ? sprintf('TIMESTAMP(%d)', $type->precision) : 'TIMESTAMP',
			StorageTypeKind::TIME => $type->precision !== null ? sprintf('TIME(%d)', $type->precision) : 'TIME',
			StorageTypeKind::JSON => 'JSONB',
			StorageTypeKind::UUID => 'UUID',
		};
	}
}
