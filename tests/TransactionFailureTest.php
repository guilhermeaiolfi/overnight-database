<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\Database;
use ON\Database\Exception\TransactionException;
use PDO;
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
		$this->expectException(TransactionException::class);
		try {
			$db->transaction(static fn () => $db->sql('INSERT INTO notes VALUES (1)'));
		} finally {
			self::assertSame([], $db->fetchAll('SELECT * FROM notes'));
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function commitCases(): iterable
	{
		yield 'still active' => [false];
		yield 'confirmation lost after commit' => [true];
	}

	#[DataProvider('commitCases')]
	public function testUnconfirmedCommitNeverReturnsSuccess(bool $persisted): void
	{
		$pdo = new class('sqlite::memory:') extends PDO {
			public bool $persisted;

			public function commit(): bool
			{
				if ($this->persisted) {
					parent::commit();
				}

				return false;
			}
		};
		$pdo->persisted = $persisted;
		$db = $this->database($pdo);
		$this->expectException(TransactionException::class);
		try {
			$db->transaction(static fn () => $db->sql('INSERT INTO notes VALUES (1)'));
		} finally {
			self::assertFalse($pdo->inTransaction());
			self::assertSame($persisted ? [['id' => 1]] : [], $db->fetchAll('SELECT * FROM notes'));
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function rollbackCases(): iterable
	{
		yield 'returns false' => [false];
		yield 'throws' => [true];
	}

	#[DataProvider('rollbackCases')]
	public function testRecoveryKeepsBothFailures(bool $throws): void
	{
		$pdo = new class('sqlite::memory:') extends PDO {
			public ?Throwable $error = null;

			public function rollBack(): bool
			{
				if ($this->error !== null) {
					throw $this->error;
				}

				return false;
			}
		};
		$pdo->error = $throws ? new RuntimeException('driver error') : null;
		$initial = new RuntimeException('callback error');
		try {
			Database::fromPdo($pdo)->transaction(static fn () => throw $initial);
		} catch (TransactionException $e) {
			self::assertSame($initial, $e->getPrevious());
			self::assertNotNull($e->rollbackFailure);
			if ($throws) {
				self::assertSame($pdo->error, $e->rollbackFailure);
			}
		}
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
