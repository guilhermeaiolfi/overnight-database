<?php

declare(strict_types=1);

namespace ON\Database\Sql\Dialect;

use ON\Database\DatabaseFamily;
use ON\Database\Query\Write\WriteReadback;
use ON\Database\Schema\StorageType;
use ON\Database\Sql\SqlFragment;

/**
 * Isolates dialect-specific quoting, pagination, RETURNING, conflict handling, and column types.
 */
interface DialectInterface
{
	public function family(): DatabaseFamily;

	public function quoteIdentifier(string $identifier): string;

	public function quoteQualified(string ...$identifiers): string;

	public function compileLimitOffset(?int $limit, ?int $offset): SqlFragment;

	/** Verification reads may require locks even when RETURNING syntax is available. */
	public function getWriteReadback(): WriteReadback;

	public function supportsSelectForUpdate(): bool;

	public function supportsInsertReturning(): bool;

	public function supportsUpdateReturning(): bool;

	public function supportsDeleteReturning(): bool;

	public function supportsOnConflictDoNothing(): bool;

	public function usesOutputClause(): bool;

	public function compileStorageType(StorageType $type): string;
}
