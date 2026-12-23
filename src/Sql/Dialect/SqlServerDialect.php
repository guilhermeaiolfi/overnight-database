<?php

declare(strict_types=1);

namespace ON\Database\Sql\Dialect;

use ON\Database\DatabaseFamily;
use ON\Database\Schema\StorageType;
use ON\Database\Schema\StorageTypeKind;
use ON\Database\Sql\SqlFragment;

final class SqlServerDialect extends AbstractDialect
{
	public function family(): DatabaseFamily
	{
		return DatabaseFamily::SqlServer;
	}

	public function quoteIdentifier(string $identifier): string
	{
		return '[' . str_replace(']', ']]', $identifier) . ']';
	}

	public function compileLimitOffset(?int $limit, ?int $offset): SqlFragment
	{
		if ($limit === null && $offset === null) {
			return SqlFragment::raw('');
		}

		$parts = ['OFFSET ? ROWS'];
		$params = [$offset ?? 0];

		if ($limit !== null) {
			$parts[] = 'FETCH NEXT ? ROWS ONLY';
			$params[] = $limit;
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
		return false;
	}

	public function usesOutputClause(): bool
	{
		return true;
	}

	public function compileStorageType(StorageType $type): string
	{
		return match ($type->kind) {
			StorageTypeKind::INT => 'INT',
			StorageTypeKind::BIGINT => 'BIGINT',
			StorageTypeKind::FLOAT => 'FLOAT',
			StorageTypeKind::DECIMAL => sprintf('DECIMAL(%d,%d)', $type->precision ?? 10, $type->scale ?? 2),
			StorageTypeKind::BOOL => 'BIT',
			StorageTypeKind::STRING => $type->length !== null ? sprintf('NVARCHAR(%d)', $type->length) : 'NVARCHAR(MAX)',
			StorageTypeKind::TEXT => 'NVARCHAR(MAX)',
			StorageTypeKind::BINARY => $type->length !== null ? sprintf('VARBINARY(%d)', $type->length) : 'VARBINARY(MAX)',
			StorageTypeKind::DATE => 'DATE',
			StorageTypeKind::DATETIME => $type->precision !== null ? sprintf('DATETIME2(%d)', $type->precision) : 'DATETIME2',
			StorageTypeKind::TIME => $type->precision !== null ? sprintf('TIME(%d)', $type->precision) : 'TIME',
			StorageTypeKind::JSON => 'NVARCHAR(MAX)',
			StorageTypeKind::UUID => 'UNIQUEIDENTIFIER',
		};
	}
}
