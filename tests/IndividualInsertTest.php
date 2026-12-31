<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Expr;
use ON\Database\Query\Write\PersistenceCommand;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IndividualInsertTest extends TestCase
{
	public function testCompositeMembershipNeedsNoReadAndStrictInsertsStillFail(): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			public int $reads = 0;

			/** @param array<int, mixed> $options */
			public function prepare(string $query, array $options = []): \PDOStatement|false
			{
				if (str_starts_with($query, 'SELECT')) {
					$this->reads++;
				}

				return parent::prepare($query, $options);
			}
		};
		$db = Database::fromPdo($pdo);
		$db->sql('CREATE TABLE links (a INTEGER, b INTEGER, PRIMARY KEY(a, b))');
		$key = ['a', 'b'];
		$cmd = PersistenceCommand::insert('links', ['a' => 2, 'b' => 4]);
		self::assertFalse($db->executeInsert($cmd, [$key], match: $key)->recovered);
		$existing = $db->executeInsert($cmd, [$key], match: $key);
		self::assertTrue($existing->recovered);
		self::assertSame($cmd->values, $existing->firstRow());
		self::assertSame(0, $pdo->reads);
		$this->expectException(QueryExecutionException::class);
		$db->executeInsert($cmd, [$key]);
	}

	#[DataProvider('returningModes')]
	public function testMatchUsesStoredValuesAndRejectsUnrelatedAndAmbiguousKeys(bool $native): void
	{
		$db = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: $native);
		$db->sql("CREATE TABLE links (id INTEGER PRIMARY KEY, code TEXT COLLATE NOCASE UNIQUE, note TEXT, stamp TEXT DEFAULT 'now')");
		$db->sql("INSERT INTO links VALUES (4, 'A', 'private', 'old'), (5, 'B', 'other', 'new')");
		$keys = [['id'], ['code']];
		$command = PersistenceCommand::insert('links', ['id' => 9, 'code' => 'a', 'note' => 'proposed'], ['id', 'stamp']);
		$result = $db->executeInsert($command, $keys, match: ['code']);
		self::assertTrue($result->recovered);
		self::assertSame(['code' => 'A', 'id' => 4, 'stamp' => 'old'], $result->firstRow());
		try {
			$db->executeInsert(PersistenceCommand::insert('links', ['id' => 5, 'code' => 'C']), $keys, match: ['code']);
			self::fail('Unrelated conflict accepted.');
		} catch (QueryExecutionException) {
			self::assertFalse($db->connection()->isInTransaction());
		}
		$this->expectException(UnsafeWriteException::class);
		$db->executeInsert(PersistenceCommand::insert('links', ['id' => 5, 'code' => 'a']), $keys, match: ['code']);
	}

	public function testEmptyProjectionExecutesOneStatementWithoutLookingUpIdentity(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->expects(self::once())->method('execute')->with('INSERT INTO `notes` (`title`) VALUES (?)', ['draft'])->willReturn(1);
		$connection->expects(self::never())->method('fetchAll');
		$connection->expects(self::never())->method('lastInsertId');
		$connection->expects(self::never())->method('transaction');
		$result = (new Database($connection))->executeInsert(PersistenceCommand::insert('notes', ['title' => 'draft']), [], true);
		self::assertSame(1, $result->affectedRows);
		self::assertNull($result->generatedId);
		self::assertSame([], $result->rows);
	}

	#[DataProvider('returningModes')]
	public function testIdentityOnlyUsesOneWriteWithNoReadback(bool $native): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn($native ? DatabaseFamily::PostgreSQL : DatabaseFamily::MySQL);
		$connection->method('transaction')->willReturnCallback(static fn (callable $write): mixed => $write());
		if ($native) {
			$connection->expects(self::once())->method('fetchAll')
				->with('INSERT INTO "notes" DEFAULT VALUES RETURNING "note_key"', [])->willReturn([['note_key' => '0042']]);
			$connection->expects(self::never())->method('execute');
			$connection->expects(self::never())->method('lastInsertId');
		} else {
			$connection->expects(self::never())->method('fetchAll');
			$connection->expects(self::once())->method('execute')->with('INSERT INTO `notes` () VALUES ()', [])->willReturn(1);
			$connection->expects(self::once())->method('lastInsertId')->willReturn('42');
		}
		$insert = PersistenceCommand::insertDefaults('notes', returning: ['note_key'], generatedIdColumn: 'note_key');
		$result = (new Database($connection))->executeInsert(
			$insert,
			[['note_key']],
			autoIncrement: ! $native,
			sequence: $native ? 'notes_id_seq' : null,
		);
		$id = $native ? '0042' : 42;
		self::assertSame(1, $result->affectedRows);
		self::assertSame($id, $result->generatedId);
		self::assertSame([['note_key' => $id]], $result->rows);
	}

	/** @return iterable<array{bool}> */
	public static function returningModes(): iterable
	{
		yield 'nativo' => [true];
		yield 'fallback' => [false];
	}

	public function testNamedSequenceRecoversIdentityWithoutReadback(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('transaction')->willReturnCallback(static fn (callable $write): mixed => $write());
		$connection->expects(self::once())->method('execute')
			->with('INSERT INTO `notes` (`title`) VALUES (?)', ['draft'])->willReturn(1);
		$connection->expects(self::once())->method('lastInsertId')->with('notes_id_seq')->willReturn('42');
		$connection->expects(self::never())->method('fetchAll');
		$connection->expects(self::never())->method('fetchOne');
		$insert = PersistenceCommand::insert('notes', ['title' => 'draft'], ['id']);

		$result = (new Database($connection))->executeInsert($insert, [['id']], sequence: 'notes_id_seq');

		self::assertSame(1, $result->affectedRows);
		self::assertSame(42, $result->generatedId);
		self::assertSame([['id' => 42]], $result->rows);
	}

	public function testSqliteFallbackReadsDefaultsForGeneratedRowIdZero(): void
	{
		$db = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: false);
		$db->sql("CREATE TABLE notes (id INTEGER PRIMARY KEY, stamp TEXT DEFAULT '0007')");
		$db->sql('INSERT INTO notes (id) VALUES (-1)');
		$insert = PersistenceCommand::insertDefaults('notes', ['id', 'stamp']);

		$result = $db->executeInsert($insert, [['id']], autoIncrement: true);

		self::assertSame(1, $result->affectedRows);
		self::assertSame(0, $result->generatedId);
		self::assertSame([['id' => 0, 'stamp' => '0007']], $result->rows);
	}

	public function testMySqlZeroLastInsertIdCannotIdentifyRowForReadback(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('transaction')->willReturnCallback(static fn (callable $write): mixed => $write());
		$connection->expects(self::once())->method('execute')->willReturn(1);
		$connection->expects(self::once())->method('lastInsertId')->willReturn('0');
		$connection->expects(self::never())->method('fetchAll');
		$connection->expects(self::never())->method('fetchOne');
		$insert = PersistenceCommand::insertDefaults('notes', ['id', 'stamp']);

		$this->expectException(UnsupportedOperationException::class);
		$this->expectExceptionMessage('stable unique key');
		(new Database($connection))->executeInsert($insert, [['id']], autoIncrement: true);
	}

	#[DataProvider('returningModes')]
	public function testReturnsStateAfterTriggersUsingPhysicalTextKeyOrCompositeUniqueKey(bool $native): void
	{
		$db = $this->sqliteWithoutLastId($native);
		$db->sql("CREATE TABLE app_notes (
			note_key TEXT PRIMARY KEY DEFAULT '0042', tenant INTEGER, slug TEXT, stamp INTEGER DEFAULT 0,
			UNIQUE (tenant, slug)
		)");
		$db->sql('CREATE TRIGGER app_stamp AFTER INSERT ON app_notes BEGIN
			UPDATE app_notes SET stamp = 17 WHERE note_key = new.note_key;
		END');
		$insert = PersistenceCommand::insert('main.notes', ['tenant' => 7, 'slug' => '001'], ['note_key', 'stamp'], generatedIdColumn: 'note_key');
		$result = $db->executeInsert($insert, [['note_key'], ['tenant', 'slug']]);
		self::assertSame('0042', $result->generatedId);
		self::assertSame([['note_key' => '0042', 'stamp' => 17]], $result->rows);
	}

	public function testExplicitPrimaryKeyDisablesLastIdEvenWithAutoIncrementFlag(): void
	{
		$db = $this->sqliteWithoutLastId(false);
		$db->sql('CREATE TABLE app_notes (note_key INTEGER PRIMARY KEY AUTOINCREMENT, stamp INTEGER DEFAULT 17)');
		$insert = PersistenceCommand::insert('notes', ['note_key' => 42], ['*'], generatedIdColumn: 'note_key');
		$result = $db->executeInsert($insert, [['note_key']], autoIncrement: true);
		self::assertNull($result->generatedId);
		self::assertSame([['note_key' => 42, 'stamp' => 17]], $result->rows);
	}

	#[DataProvider('returningModes')]
	public function testIgnoredInsertDoesNotReuseEarlierIdentityOrReturnExistingRow(bool $native): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			public bool $blockLastId = false;

			public function lastInsertId(?string $name = null): string|false
			{
				if ($this->blockLastId) {
					throw new RuntimeException('An ignored INSERT must not query lastInsertId().');
				}

				return parent::lastInsertId($name);
			}
		};
		$db = Database::fromPdo($pdo, insertReturning: $native);
		$db->sql('CREATE TABLE notes (note_key INTEGER PRIMARY KEY, title TEXT UNIQUE)');
		$db->sql("INSERT INTO notes VALUES (42, 'draft')");
		self::assertSame('42', $pdo->lastInsertId());
		$pdo->blockLastId = true;
		$insert = PersistenceCommand::insert('notes', ['title' => 'draft'], ['note_key', 'title'], ['title'], 'note_key');
		$result = $db->executeInsert($insert, [['note_key'], ['title']], autoIncrement: true);
		self::assertSame(0, $result->affectedRows);
		self::assertNull($result->generatedId);
		self::assertSame([], $result->rows);
		self::assertSame([['note_key' => 42, 'title' => 'draft']], $db->fetchAll('SELECT * FROM notes'));
	}

	public function testFallbackRejectsUnknownOrNullableKeysBeforeWriting(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->expects(self::never())->method('execute');
		$connection->expects(self::never())->method('fetchAll');
		$connection->expects(self::never())->method('lastInsertId');
		$insert = PersistenceCommand::insert('notes', ['slug' => null, 'token' => Expr::raw('UUID()')], ['note_key', 'stamp'], generatedIdColumn: 'note_key');

		$this->expectException(UnsupportedOperationException::class);
		$this->expectExceptionMessage('stable unique key');
		(new Database($connection))->executeInsert($insert, [['note_key'], ['slug'], ['token']]);
	}

	public function testAmbiguousReadbackRollsBackInsideAnExistingTransaction(): void
	{
		$db = $this->sqliteWithoutLastId(false);
		$db->sql("CREATE TABLE app_notes (note_key TEXT PRIMARY KEY DEFAULT '0042', title TEXT)");
		$insert = PersistenceCommand::insert('notes', ['title' => 'draft'], ['note_key'], generatedIdColumn: 'note_key');
		$db->transaction(static function () use ($db, $insert): void {
			$db->sql("INSERT INTO app_notes VALUES ('earlier', 'draft')");
			try {
				$db->executeInsert($insert, [['note_key'], ['title']]);
				self::fail('Expected an ambiguous readback to be rejected.');
			} catch (UnsafeWriteException $failure) {
				self::assertStringContainsString('could not re-read exactly one row', $failure->getMessage());
			}
		});
		self::assertSame([['note_key' => 'earlier']], $db->fetchAll('SELECT note_key FROM app_notes'));
	}

	public function testMissingRowAfterTriggerRollsBackItsSideEffects(): void
	{
		$db = $this->sqliteWithoutLastId(true);
		$db->sql('CREATE TABLE app_notes (note_key INTEGER PRIMARY KEY, stamp INTEGER DEFAULT 17)');
		$db->sql('CREATE TRIGGER remove_key AFTER INSERT ON app_notes BEGIN
			UPDATE app_notes SET note_key = new.note_key + 100 WHERE note_key = new.note_key;
		END');
		$insert = PersistenceCommand::insertDefaults('notes', ['note_key', 'stamp'], 'note_key');
		try {
			$db->executeInsert($insert, [['note_key']]);
			self::fail('Expected the missing readback to be rejected.');
		} catch (UnsafeWriteException $failure) {
			self::assertStringContainsString('could not re-read exactly one row', $failure->getMessage());
		}
		self::assertSame([], $db->fetchAll('SELECT * FROM app_notes'));
	}

	private function sqliteWithoutLastId(bool $native): Database
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			public function lastInsertId(?string $name = null): string|false
			{
				throw new RuntimeException('lastInsertId() must not be called.');
			}
		};

		return Database::fromPdo($pdo, tablePrefix: 'app_', insertReturning: $native);
	}
}
