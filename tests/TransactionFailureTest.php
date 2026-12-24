<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\Database;
use ON\Database\Exception\TransactionException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class TransactionFailureTest extends TestCase
{
	public function testRefusedBeginPreventsAutocommit(): void
	{
		$pdo = new class('sqlite::memory:') extends PDO {
			public function beginTransaction(): bool
			{
				return false;
			}
		};
		$db = $this->database($pdo);
		try {
			$db->transaction(static fn () => $db->sql('INSERT INTO notes VALUES (1)'));
			self::fail('The callback must not run after a refused begin.');
		} catch (TransactionException $e) {
			self::assertFalse($e->indeterminate);
			self::assertNull($e->rollbackFailure);
		}
		self::assertSame([], $db->fetchAll('SELECT * FROM notes'));
	}

	/** @return iterable<string, array{bool, bool}> */
	public static function commitCases(): iterable
	{
		yield 'false with rollback' => [false, false];
		yield 'false after real commit' => [true, false];
		yield 'exception with rollback' => [false, true];
		yield 'exception after real commit' => [true, true];
	}

	#[DataProvider('commitCases')]
	public function testUnconfirmedCommitNeverReturnsSuccess(bool $persisted, bool $throws): void
	{
		$pdo = new class('sqlite::memory:') extends PDO {
			public bool $persisted;
			public ?PDOException $failure = null;

			public function commit(): bool
			{
				if ($this->persisted) {
					parent::commit();
				}
				if ($this->failure !== null) {
					throw $this->failure;
				}

				return false;
			}
		};
		$pdo->persisted = $persisted;
		$pdo->failure = $throws ? new PDOException('Commit confirmation failed.') : null;
		$db = $this->database($pdo);
		try {
			$db->transaction(static fn () => $db->sql('INSERT INTO notes VALUES (1)'));
			self::fail('An unconfirmed commit must throw.');
		} catch (TransactionException $e) {
			self::assertSame($persisted, $e->indeterminate);
			self::assertNull($e->rollbackFailure);
			if ($throws) {
				self::assertTrue($persisted);
				self::assertSame($pdo->failure, $e->getPrevious());
			} elseif ($persisted) {
				self::assertInstanceOf(TransactionException::class, $e->getPrevious());
				self::assertSame('Database commit was not confirmed.', $e->getPrevious()->getMessage());
			} else {
				self::assertNull($e->getPrevious());
			}
		} catch (PDOException $e) {
			self::assertFalse($persisted);
			self::assertTrue($throws);
			self::assertSame($pdo->failure, $e);
		} finally {
			self::assertFalse($pdo->inTransaction());
			self::assertSame($persisted ? [['id' => 1]] : [], $db->fetchAll('SELECT * FROM notes'));
		}
	}

	/** @return iterable<string, array{bool, bool}> */
	public static function rollbackCases(): iterable
	{
		yield 'callback fails and rollback returns false' => [false, false];
		yield 'callback fails and rollback throws' => [false, true];
		yield 'commit fails and rollback returns false' => [true, false];
		yield 'commit fails and rollback throws' => [true, true];
	}

	#[DataProvider('rollbackCases')]
	public function testRecoveryKeepsBothFailures(bool $commitFails, bool $throws): void
	{
		$pdo = new class('sqlite::memory:') extends PDO {
			public ?Throwable $commitFailure = null;
			public ?Throwable $rollbackFailure = null;

			public function commit(): bool
			{
				if ($this->commitFailure !== null) {
					throw $this->commitFailure;
				}

				return parent::commit();
			}

			public function rollBack(): bool
			{
				if ($this->rollbackFailure !== null) {
					throw $this->rollbackFailure;
				}

				return false;
			}
		};
		$initial = $commitFails ? new PDOException('commit error') : new RuntimeException('callback error');
		$pdo->commitFailure = $commitFails ? $initial : null;
		$pdo->rollbackFailure = $throws ? new PDOException('rollback error') : null;
		$db = $this->database($pdo);
		try {
			$db->transaction(static function () use ($db, $commitFails, $initial): void {
				$db->sql('INSERT INTO notes VALUES (1)');
				if (! $commitFails) {
					throw $initial;
				}
			});
			self::fail('A failed recovery must throw.');
		} catch (TransactionException $e) {
			self::assertSame($initial, $e->getPrevious());
			self::assertTrue($e->indeterminate);
			if ($throws) {
				self::assertSame($pdo->rollbackFailure, $e->rollbackFailure);
			} else {
				self::assertInstanceOf(TransactionException::class, $e->rollbackFailure);
				self::assertSame('Database rollback was not confirmed.', $e->rollbackFailure->getMessage());
			}
		}
		self::assertTrue($pdo->inTransaction());
	}

	public function testCallbackFailureIsRethrownByIdentityAfterRollback(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$db = $this->database($pdo);
		$cause = new RuntimeException('callback error');
		$failure = null;
		try {
			$db->transaction(static function () use ($db, $cause): void {
				$db->sql('INSERT INTO notes VALUES (1)');
				throw $cause;
			});
		} catch (RuntimeException $e) {
			$failure = $e;
		}
		self::assertSame($cause, $failure);
		self::assertFalse($pdo->inTransaction());
		self::assertSame([], $db->fetchAll('SELECT * FROM notes'));
	}

	public function testCallbackThatCommitsThenThrowsHasAnIndeterminateOutcome(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$db = $this->database($pdo);
		$cause = new RuntimeException('callback error after manual commit');
		$failure = null;
		try {
			$db->transaction(static function () use ($db, $pdo, $cause): void {
				$db->sql('INSERT INTO notes VALUES (1)');
				$pdo->commit();
				throw $cause;
			});
		} catch (TransactionException $e) {
			$failure = $e;
		}
		self::assertInstanceOf(TransactionException::class, $failure);
		self::assertSame($cause, $failure->getPrevious());
		self::assertTrue($failure->indeterminate);
		self::assertNull($failure->rollbackFailure);
		self::assertFalse($pdo->inTransaction());
		self::assertSame([['id' => 1]], $db->fetchAll('SELECT * FROM notes'));
	}

	public function testRecoveryStateCheckFailureKeepsThePrimaryCause(): void
	{
		$pdo = new class('sqlite::memory:') extends PDO {
			public ?PDOException $stateFailure = null;

			public function inTransaction(): bool
			{
				if ($this->stateFailure !== null) {
					throw $this->stateFailure;
				}

				return parent::inTransaction();
			}
		};
		$db = $this->database($pdo);
		$cause = new RuntimeException('callback error');
		$stateFailure = new PDOException('transaction status unavailable');
		$failure = null;
		try {
			$db->transaction(static function () use ($db, $pdo, $cause, $stateFailure): void {
				$db->sql('INSERT INTO notes VALUES (1)');
				$pdo->stateFailure = $stateFailure;
				throw $cause;
			});
		} catch (TransactionException $e) {
			$failure = $e;
		} finally {
			$pdo->stateFailure = null;
			$pdo->rollBack();
		}
		self::assertInstanceOf(TransactionException::class, $failure);
		self::assertSame($cause, $failure->getPrevious());
		self::assertTrue($failure->indeterminate);
		self::assertSame($stateFailure, $failure->rollbackFailure);
		self::assertSame([], $db->fetchAll('SELECT * FROM notes'));
	}

	public function testSavepointFailureSkipsCallbackAndRestoresDepth(): void
	{
		$pdo = new class('sqlite::memory:') extends PDO {
			/** @var list<string> */
			public array $attempts = [];

			public function exec(string $statement): int|false
			{
				if (str_starts_with($statement, 'SAVEPOINT ')) {
					$this->attempts[] = $statement;
					if (count($this->attempts) === 1) {
						return false;
					}
				}

				return parent::exec($statement);
			}
		};
		$db = $this->database($pdo);
		$db->transaction(static function () use ($db): void {
			try {
				$db->transaction(static fn () => self::fail('No savepoint.'));
			} catch (TransactionException) {
				$db->transaction(static fn () => $db->sql('INSERT INTO notes VALUES (2)'));
			}
		});
		self::assertCount(2, $pdo->attempts);
		self::assertSame($pdo->attempts[0], $pdo->attempts[1]);
		self::assertSame([['id' => 2]], $db->fetchAll('SELECT * FROM notes'));
	}

	public function testFailedReleaseRevertsNestedWork(): void
	{
		$pdo = new class('sqlite::memory:') extends PDO {
			public function exec(string $statement): int|false
			{
				return str_starts_with($statement, 'RELEASE ') ? false : parent::exec($statement);
			}
		};
		$db = $this->database($pdo);
		$db->transaction(static function () use ($db): void {
			try {
				$db->transaction(static fn () => $db->sql('INSERT INTO notes VALUES (1)'));
			} catch (TransactionException) {
				$db->sql('INSERT INTO notes VALUES (2)');
			}
		});
		self::assertSame([['id' => 2]], $db->fetchAll('SELECT * FROM notes'));
	}

	public function testFailedSavepointRollbackPreventsOuterCommitEvenIfCaught(): void
	{
		$pdo = new class('sqlite::memory:') extends PDO {
			public function exec(string $statement): int|false
			{
				return str_starts_with($statement, 'ROLLBACK TO ') ? false : parent::exec($statement);
			}
		};
		$db = $this->database($pdo);
		$cause = new RuntimeException('abort nested');
		try {
			$db->transaction(static function () use ($db, $cause): void {
				$db->sql('INSERT INTO notes VALUES (1)');
				try {
					$db->transaction(static function () use ($db, $cause): void {
						$db->sql('INSERT INTO notes VALUES (2)');
						throw $cause;
					});
				} catch (RuntimeException) {
					// The outer operation handled the inner error and would otherwise commit.
				}
			});
			self::fail('The outer transaction must not commit.');
		} catch (TransactionException $e) {
			self::assertSame($cause, $e->getPrevious());
		}
		self::assertFalse($pdo->inTransaction());
		self::assertSame([], $db->fetchAll('SELECT * FROM notes'));
		self::assertSame(42, $db->transaction(static fn () => 42));
	}

	private function database(PDO $pdo): Database
	{
		$db = Database::fromPdo($pdo);
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');

		return $db;
	}
}
