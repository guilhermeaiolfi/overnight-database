<?php

declare(strict_types=1);

namespace ON\Database;

use ON\Database\Exception\TransactionException;
use Throwable;

/**
 * Executes positional SQL parameters on a single connection.
 *
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 */
interface ConnectionInterface extends DatabasePlatformInterface
{
	/**
	 * Returns null when the underlying adapter cannot report its transaction state.
	 */
	public function isInTransaction(): ?bool;

	/** An unprefixed connection returns an empty string. */
	public function tablePrefix(): string;

	/**
	 * @param list<mixed> $params
	 * @return list<array<string, mixed>>
	 */
	public function fetchAll(string $sql, array $params = []): array;

	/**
	 * @param list<mixed> $params
	 * @return array<string, mixed>|null
	 */
	public function fetchOne(string $sql, array $params = []): ?array;

	/**
	 * @param list<mixed> $params
	 * @return iterable<array<string, mixed>>
	 */
	public function iterate(string $sql, array $params = []): iterable;

	/**
	 * @param list<mixed> $params
	 */
	public function execute(string $sql, array $params = []): int;

	public function lastInsertId(?string $sequence = null): string|false;

	/**
	 * Runs the callback in a transaction or, inside an active transaction, in a savepoint.
	 * Returns the callback result after the boundary completes successfully.
	 * Callers that require a top-level transaction should require isInTransaction() === false.
	 *
	 * A confirmed rollback preserves the original callback or commit exception by identity.
	 * If the driver returns false for begin or commit, the connection reports a TransactionException.
	 * A refused begin skips the callback. A refused commit followed by confirmed rollback has
	 * TransactionException::$indeterminate set to false.
	 *
	 * An unexpectedly ended transaction or a failed recovery has
	 * TransactionException::$indeterminate set to true. When available, getPrevious() holds the
	 * primary failure and rollbackFailure holds the error from rollback or its state check.
	 * An indeterminate nested boundary prevents managed enclosing transactions from committing.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 * @throws TransactionException When the transaction boundary fails or its outcome is indeterminate.
	 * @throws Throwable The original callback or driver failure when propagated directly.
	 */
	public function transaction(callable $callback): mixed;
}
