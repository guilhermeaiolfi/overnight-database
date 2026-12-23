<?php

declare(strict_types=1);

namespace ON\Database\Sql\Dialect;

use ON\Database\DatabaseFamily;
use ON\Database\Schema\StorageType;
use ON\Database\Schema\StorageTypeKind;

final class SqliteDialect extends AbstractDialect
{
	public function family(): DatabaseFamily
	{
		return DatabaseFamily::Sqlite;
	}

	public function quoteIdentifier(string $identifier): string
	{
		return '"' . str_replace('"', '""', $identifier) . '"';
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
			StorageTypeKind::INT, StorageTypeKind::BIGINT, StorageTypeKind::BOOL => 'INTEGER',
			StorageTypeKind::FLOAT => 'REAL',
			StorageTypeKind::DECIMAL => 'NUMERIC',
			StorageTypeKind::STRING, StorageTypeKind::TEXT, StorageTypeKind::DATE, StorageTypeKind::DATETIME, StorageTypeKind::TIME, StorageTypeKind::JSON, StorageTypeKind::UUID => 'TEXT',
			StorageTypeKind::BINARY => 'BLOB',
		};
	}
}
