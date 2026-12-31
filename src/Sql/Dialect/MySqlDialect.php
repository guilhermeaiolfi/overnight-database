<?php

declare(strict_types=1);

namespace ON\Database\Sql\Dialect;

use ON\Database\DatabaseFamily;
use ON\Database\Query\Write\WriteReadback;
use ON\Database\Schema\StorageType;
use ON\Database\Schema\StorageTypeKind;
use ON\Database\Sql\SqlFragment;

final class MySqlDialect extends AbstractDialect
{
	public function __construct(
		private readonly DatabaseFamily $family = DatabaseFamily::MySQL,
		private readonly ?bool $insertReturningOverride = null,
		private readonly bool $updateReturning = false,
		private readonly bool $deleteReturning = false,
	) {
	}

	public function family(): DatabaseFamily
	{
		return $this->family;
	}

	public function getWriteReadback(): WriteReadback
	{
		return WriteReadback::Locked;
	}

	public function supportsSelectForUpdate(): bool
	{
		return true;
	}

	public function quoteIdentifier(string $identifier): string
	{
		return '`' . str_replace('`', '``', $identifier) . '`';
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
		} else {
			// MySQL requires LIMIT when OFFSET is specified
			$parts[] = 'LIMIT 18446744073709551615';
		}

		if ($offset !== null) {
			$parts[] = 'OFFSET ?';
			$params[] = $offset;
		}

		return SqlFragment::withParameters(implode(' ', $parts), $params);
	}

	public function supportsInsertReturning(): bool
	{
		if ($this->insertReturningOverride !== null) {
			return $this->insertReturningOverride;
		}

		return $this->family === DatabaseFamily::MariaDB;
	}

	public function supportsUpdateReturning(): bool
	{
		// This is syntax support. Unchanged matches can be absent from the result (MDEV-41113).
		return $this->family === DatabaseFamily::MariaDB && $this->updateReturning;
	}

	public function supportsDeleteReturning(): bool
	{
		return $this->family === DatabaseFamily::MariaDB && $this->deleteReturning;
	}

	public function supportsOnConflictDoNothing(): bool
	{
		return false;
	}

	public function compileStorageType(StorageType $type): string
	{
		$unsigned = $type->unsigned ? ' UNSIGNED' : '';

		return match ($type->kind) {
			StorageTypeKind::INT => 'INT' . $unsigned,
			StorageTypeKind::BIGINT => 'BIGINT' . $unsigned,
			StorageTypeKind::FLOAT => 'DOUBLE' . $unsigned,
			StorageTypeKind::DECIMAL => $this->decimalType($type, 'DECIMAL', 'DECIMAL(10, 2)') . $unsigned,
			StorageTypeKind::BOOL => 'TINYINT(1)',
			StorageTypeKind::STRING => sprintf('VARCHAR(%d)', $type->length ?? 255),
			StorageTypeKind::TEXT => 'TEXT',
			StorageTypeKind::BINARY => $type->length !== null ? sprintf('VARBINARY(%d)', $type->length) : 'BLOB',
			StorageTypeKind::DATE => 'DATE',
			StorageTypeKind::DATETIME => $type->precision !== null ? sprintf('DATETIME(%d)', $type->precision) : 'DATETIME',
			StorageTypeKind::TIME => $type->precision !== null ? sprintf('TIME(%d)', $type->precision) : 'TIME',
			StorageTypeKind::JSON => 'JSON',
			StorageTypeKind::UUID => 'CHAR(36)',
		};
	}
}
