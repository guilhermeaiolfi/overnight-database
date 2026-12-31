<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use InvalidArgumentException;
use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UniqueConstraintViolation;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Expr;
use ON\Database\Query\Write\PersistenceCommand;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
		self::assertSame(1, $db->insertOrMatch($cmd, $key)->affectedRows);
		$existing = $db->insertOrMatch($cmd, $key);
		self::assertSame(1, $existing->matchedRows);
		self::assertSame([], $existing->rows);
		self::assertSame(0, $pdo->reads);
		$this->expectException(QueryExecutionException::class);
		$db->insert($cmd);
	}

	#[DataProvider('returningModes')]
	public function testMatchUsesStoredValuesAndIgnoresConflictingInsertDefaults(bool $native): void
	{
		$db = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: $native);
		$db->sql("CREATE TABLE links (id INTEGER PRIMARY KEY, code TEXT COLLATE NOCASE UNIQUE, note TEXT, stamp TEXT DEFAULT 'now')");
		$db->sql("INSERT INTO links VALUES (4, 'A', 'private', 'old'), (5, 'B', 'other', 'new')");
		$command = PersistenceCommand::insert('links', ['id' => 9, 'code' => 'a', 'note' => 'proposed'], ['code', 'id', 'stamp']);
		$result = $db->insertOrMatch($command, ['code']);
		self::assertSame(1, $result->matchedRows);
		self::assertSame(['code' => 'A', 'id' => 4, 'stamp' => 'old'], $result->firstRow());
		try {
			$db->insertOrMatch(PersistenceCommand::insert('links', ['id' => 5, 'code' => 'C']), ['code']);
			self::fail('Unrelated conflict accepted.');
		} catch (QueryExecutionException) {
			self::assertFalse($db->connection()->isInTransaction());
		}
		$existing = PersistenceCommand::insert('links', ['id' => 5, 'code' => 'a'], ['id']);
		self::assertSame(['id' => 4], $db->insertOrMatch($existing, ['code'])->firstRow());
		self::assertSame([['id' => 4, 'code' => 'A'], ['id' => 5, 'code' => 'B']], $db->fetchAll('SELECT id, code FROM links ORDER BY id'));
	}

	public function testOnlyTheRequestedEmailDeterminesTheMatch(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (email TEXT UNIQUE, username TEXT UNIQUE)');
		$db->sql("INSERT INTO users VALUES ('alice@example.org', 'alice'), ('bob@example.org', 'bob')");
		$before = $db->fetchAll('SELECT * FROM users ORDER BY email');
		$command = PersistenceCommand::insert('users', ['email' => 'alice@example.org', 'username' => 'bob'], ['username']);
		self::assertSame(['username' => 'alice'], $db->insertOrMatch($command, ['email'])->firstRow());
		self::assertSame($before, $db->fetchAll('SELECT * FROM users ORDER BY email'));
	}

	public function testAmbiguousMatchDoesNotPickAnArbitraryRow(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'same'), (2, 'same')");
		$this->expectException(UnsafeWriteException::class);
		$db->insertOrMatch(PersistenceCommand::insert('users', ['id' => 1, 'email' => 'same']), ['email']);
	}

	public function testPhysicalIndexOrderAndIdentifierCasingDoNotChangeMembership(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE Links (Owner INTEGER, Target INTEGER, note TEXT, PRIMARY KEY(Owner, Target))');
		$key = ['target', 'owner'];
		$values = ['target' => 4, 'owner' => 2];
		$insert = PersistenceCommand::insert('links', $values + ['note' => 'stored'], ['note']);
		self::assertSame(['note' => 'stored'], $db->insertOrMatch($insert, $key)->firstRow());
		$command = PersistenceCommand::insert('links', $values);
		self::assertSame(1, $db->insertOrMatch($command, $key)->matchedRows);
		$projected = PersistenceCommand::insert('links', $values, ['note']);
		self::assertSame(['note' => 'stored'], $db->insertOrMatch($projected, $key)->firstRow());
	}

	#[DataProvider('returningModes')]
	public function testExplicitKeyUsesThePhysicalColumnSpellingForReadback(bool $native): void
	{
		$db = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: $native);
		$db->sql('CREATE TABLE Notes (NoteKey TEXT PRIMARY KEY, title TEXT)');
		$command = PersistenceCommand::insert('Notes', ['notekey' => 'a'], ['notekey', 'TITLE']);
		$result = $db->insert($command);
		self::assertNull($result->generatedId);
		self::assertSame(['NoteKey' => 'a', 'title' => null], $result->firstRow());
		self::assertSame($result->firstRow(), $db->insertOrMatch($command, ['NoteKey'])->firstRow());
	}

	public function testSuppressedInsertRollsBackTriggerEffectsInsideCallerTransaction(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE links (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE audit (seq INTEGER PRIMARY KEY)');
		$db->sql('CREATE TRIGGER skip BEFORE INSERT ON links BEGIN INSERT INTO audit VALUES (1); SELECT RAISE(IGNORE); END');
		$db->transaction(static function () use ($db): void {
			try {
				$db->insertOrMatch(PersistenceCommand::insert('links', ['id' => 1]), ['id']);
				self::fail('A suppressed INSERT cannot establish membership.');
			} catch (UnsafeWriteException) {
				self::assertSame([], $db->fetchAll('SELECT * FROM audit'));
			}
		});
	}

	public function testAnUnrelatedTriggerViolationCannotMatchAnExistingRow(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE links (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE audit (seq INTEGER PRIMARY KEY)');
		$db->sql('INSERT INTO links VALUES (1)');
		$db->sql('INSERT INTO audit VALUES (1)');
		$db->sql('CREATE TRIGGER log BEFORE INSERT ON links BEGIN INSERT INTO audit VALUES (1); END');
		$this->expectException(UniqueConstraintViolation::class);
		$this->expectExceptionMessage('audit.seq');
		$db->insertOrMatch(PersistenceCommand::insert('links', ['id' => 1]), ['id']);
	}

	public function testRequestedProjectionReadsStoredTypesOnBothPaths(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE links (a TEXT, b REAL, PRIMARY KEY (a, b))');
		$command = PersistenceCommand::insert('links', ['a' => 2, 'b' => 4], ['a', 'b']);
		foreach ([1, 0] as $affected) {
			$result = $db->insertOrMatch($command, ['a', 'b']);
			self::assertSame($affected, $result->affectedRows);
			self::assertSame(['a' => '2', 'b' => 4.0], $result->firstRow());
		}
	}

	#[DataProvider('returningModes')]
	public function testMatchingProjectsAllColumnsWithoutAssumingAnId(bool $native): void
	{
		$db = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: $native);
		$db->sql('CREATE TABLE links (owner INT, target INT, PRIMARY KEY (owner, target))');
		$pair = ['owner' => 1, 'target' => 2];
		$command = PersistenceCommand::insert('links', $pair, ['*']);
		foreach ([1, 0] as $affected) {
			$result = $db->insertOrMatch($command, array_keys($pair));
			self::assertSame($affected, $result->affectedRows);
			self::assertSame([$pair], $result->rows);
		}
	}

	public function testMatchingReadsBackByCodeWhenIdIsOnlyUniqueWithinATenant(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE docs (tenant INT, id INT DEFAULT 7, code TEXT UNIQUE, PRIMARY KEY (tenant, id))');
		$db->sql("INSERT INTO docs VALUES (1, 7, 'old')");
		$command = PersistenceCommand::insert('docs', ['tenant' => 2, 'code' => 'new'], ['id', 'tenant']);
		self::assertSame(['id' => 7, 'tenant' => 2], $db->insertOrMatch($command, ['code'])->firstRow());
	}

	public function testOmittedDefaultDoesNotChangeTheRequestedMatch(): void
	{
		$db = Database::sqliteMemory();
		$db->sql("CREATE TABLE docs (tenant INTEGER, id INTEGER DEFAULT 7, code TEXT UNIQUE, PRIMARY KEY(tenant, id))");
		$command = PersistenceCommand::insert('docs', ['tenant' => 1, 'code' => 'a'], ['id']);
		self::assertSame(['id' => 7], $db->insertOrMatch($command, ['code'])->firstRow());
		$db->sql("UPDATE docs SET code = 'b'");
		$db->sql("INSERT INTO docs VALUES (2, 8, 'a')");
		self::assertSame(['id' => 8], $db->insertOrMatch($command, ['code'])->firstRow());
	}

	#[TestWith(['expression'])]
	#[TestWith(['null'])]
	#[TestWith(['infinite'])]
	#[TestWith(['duplicate'])]
	#[TestWith(['empty'])]
	public function testMatchingRequiresVerifiableColumns(string $case): void
	{
		$db = Database::sqliteMemory();
		$values = ['code' => match ($case) {
			'expression' => Expr::raw("'dup'"),
			'null' => null,
			'infinite' => INF,
			default => 'a',
		}];
		$columns = match ($case) {
			'duplicate' => ['code', 'code'],
			'empty' => [],
			default => ['code'],
		};
		$this->expectException(InvalidArgumentException::class);
		$db->insertOrMatch(PersistenceCommand::insert('docs', $values), $columns);
	}

	#[TestWith([DatabaseFamily::MySQL])]
	#[TestWith([DatabaseFamily::MariaDB])]
	#[TestWith([DatabaseFamily::PostgreSQL])]
	public function testMatchingLocksOnlyAfterRollingBackTheInsert(DatabaseFamily $family): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn($family);
		$connection->method('isInTransaction')->willReturn(true);
		$sequence = [];
		$connection->expects(self::once())->method('transaction')->willReturnCallback(static function (callable $operation) use (&$sequence): mixed {
			try {
				return $operation();
			} catch (UniqueConstraintViolation $e) {
				$sequence[] = 'rollback';
				throw $e;
			}
		});
		$connection->expects(self::once())->method('execute')->willThrowException(new UniqueConstraintViolation('duplicate', 'INSERT'));
		$connection->expects(self::once())->method('fetchAll')->willReturnCallback(static function (string $sql, array $params) use (&$sequence): array {
			self::assertStringContainsString('LIMIT ? FOR UPDATE', $sql);
			self::assertSame(['a', 2], $params);
			$sequence[] = 'lock';

			return [['code' => 'a']];
		});
		$command = PersistenceCommand::insert('items', ['code' => 'a']);
		$result = (new Database($connection))->insertOrMatch($command, ['code']);
		self::assertSame(1, $result->matchedRows);
		self::assertSame([], $result->rows);
		self::assertSame(['rollback', 'lock'], $sequence);
	}

	public function testPostgresMatchRequiresTheExactQuotedColumn(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::PostgreSQL);
		$connection->expects(self::never())->method('transaction');
		$this->expectException(InvalidArgumentException::class);
		(new Database($connection))->insertOrMatch(PersistenceCommand::insert('notes', ['id' => 1]), ['ID']);
	}

	public function testSqlServerCannotSilentlyUseAnUnlockedMatch(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::SqlServer);
		$connection->expects(self::never())->method('transaction');
		$this->expectException(UnsupportedOperationException::class);
		(new Database($connection))->insertOrMatch(PersistenceCommand::insert('items', ['id' => 1]), ['id']);
	}

	public function testNonUniqueViolationPropagatesEvenWhenTheKeyExists(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, n INTEGER CHECK(n > 0))');
		$db->sql('INSERT INTO items VALUES (1, 1)');
		$this->expectException(QueryExecutionException::class);
		$this->expectExceptionMessage('CHECK constraint failed');
		$db->insertOrMatch(PersistenceCommand::insert('items', ['id' => 1, 'n' => 0]), ['id']);
	}

	public function testEmptyProjectionExecutesOneStatementWithoutLookingUpIdentity(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->expects(self::once())->method('execute')->with('INSERT INTO `notes` (`title`) VALUES (?)', ['draft'])->willReturn(1);
		$connection->expects(self::never())->method('fetchAll');
		$connection->expects(self::never())->method('lastInsertId');
		$connection->expects(self::never())->method('transaction');
		$result = (new Database($connection))->insert(PersistenceCommand::insert('notes', ['title' => 'draft']));
		self::assertSame(1, $result->affectedRows);
		self::assertNull($result->generatedId);
		self::assertSame([], $result->rows);
	}

	#[DataProvider('returningModes')]
	public function testIdentityOnlyDiscoversThePhysicalKeyOnceAcrossEntryPoints(bool $native): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn($native ? DatabaseFamily::PostgreSQL : DatabaseFamily::MySQL);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->method('transaction')->willReturnCallback(static fn (callable $write) => $write());
		$connection->expects(self::exactly($native ? 0 : 2))->method('execute')->willReturn(1);
		$connection->expects(self::exactly($native ? 0 : 2))->method('lastInsertId')->with(null)->willReturn('42', '43');
		$metadata = 0;
		$connection->method('fetchAll')->willReturnCallback(static function (string $sql, array $params) use (&$metadata): array {
			if (str_contains($sql, 'pg_catalog.pg_constraint')) {
				++$metadata;
				return [['attname' => 'note_key']];
			}
			if (str_contains($sql, 'information_schema')) {
				++$metadata;
				return [['key_name' => 'note_key', 'engine' => 'InnoDB', 'extra' => 'auto_increment']];
			}
			if (str_starts_with($sql, 'INSERT')) {
				self::assertStringContainsString('RETURNING "note_key"', $sql);
				return [['note_key' => '0042']];
			}
			return [['note_key' => $params[0]]];
		});
		$db = new Database($connection);
		$command = PersistenceCommand::insertDefaults('notes', ['note_key']);
		self::assertSame($native ? '0042' : 42, $db->insert($command)->generatedId);
		self::assertSame(['note_key' => $native ? '0042' : 43], $db->execute($command)->firstRow());
		self::assertSame(1, $metadata);
	}

	/** @return iterable<array{bool}> */
	public static function returningModes(): iterable
	{
		yield 'nativo' => [true];
		yield 'fallback' => [false];
	}

	public function testSchemaChangesInvalidateCachedKeys(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (old_key INTEGER PRIMARY KEY)');
		self::assertSame(1, $db->insert(PersistenceCommand::insertDefaults('notes', ['old_key']))->generatedId);
		$db->sql('DROP TABLE notes');
		$db->sql('CREATE TABLE notes (new_key INTEGER PRIMARY KEY)');
		self::assertSame(['new_key' => 1], $db->insert(PersistenceCommand::insertDefaults('notes', ['*']))->firstRow());
	}

	public function testIncompleteAndExpressionIndexesCannotProveUniqueness(): void
	{
		$db = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: false);
		$db->sql('CREATE TABLE notes (tag TEXT, active INT, note TEXT)');
		$db->sql('CREATE UNIQUE INDEX active_tag ON notes(tag) WHERE active = 1');
		$db->sql('CREATE UNIQUE INDEX normalized ON notes(tag, lower(note))');
		try {
			$db->insert(PersistenceCommand::insert('notes', ['tag' => 'x', 'note' => 'hello'], ['*']));
			self::fail('An incomplete key cannot identify a row.');
		} catch (UnsupportedOperationException) {
			self::assertSame([], $db->fetchAll('SELECT * FROM notes'));
		}
	}

	public function testSqliteFallbackReadsDefaultsForGeneratedRowIdZero(): void
	{
		$db = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: false);
		$db->sql("CREATE TABLE notes (id INTEGER PRIMARY KEY, stamp TEXT DEFAULT '0007')");
		$db->sql('INSERT INTO notes (id) VALUES (-1)');
		$insert = PersistenceCommand::insertDefaults('notes', ['id', 'stamp']);

		$result = $db->insert($insert);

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
		$connection->expects(self::once())->method('fetchAll')->willReturn([
			['key_name' => 'id', 'extra' => 'auto_increment', 'engine' => 'InnoDB'],
		]);
		$connection->expects(self::never())->method('fetchOne');
		$insert = PersistenceCommand::insertDefaults('notes', ['id', 'stamp']);

		$this->expectException(UnsupportedOperationException::class);
		$this->expectExceptionMessage('stable unique key');
		(new Database($connection))->insert($insert);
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
		$insert = PersistenceCommand::insert('main.notes', ['tenant' => 7, 'slug' => '001'], ['note_key', 'stamp']);
		$result = $db->insert($insert);
		self::assertSame('0042', $result->generatedId);
		self::assertSame([['note_key' => '0042', 'stamp' => 17]], $result->rows);
	}

	public function testExplicitPrimaryKeyDisablesLastIdOnAnAutoIncrementTable(): void
	{
		$db = $this->sqliteWithoutLastId(false);
		$db->sql('CREATE TABLE app_notes (note_key INTEGER PRIMARY KEY AUTOINCREMENT, stamp INTEGER DEFAULT 17)');
		$insert = PersistenceCommand::insert('notes', ['note_key' => 42], ['*']);
		$result = $db->insert($insert);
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
		$insert = PersistenceCommand::insert('notes', ['title' => 'draft'], ['note_key', 'title'], ['title']);
		$result = $db->insert($insert);
		self::assertSame(0, $result->affectedRows);
		self::assertNull($result->generatedId);
		self::assertSame([], $result->rows);
		self::assertSame([['note_key' => 42, 'title' => 'draft']], $db->fetchAll('SELECT * FROM notes'));
	}

	public function testFallbackRejectsUnknownOrNullableKeysBeforeWriting(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('transaction')->willReturnCallback(static fn (callable $write) => $write());
		$connection->expects(self::never())->method('execute');
		$connection->expects(self::exactly(2))->method('fetchAll')->willReturn(
			[['key_name' => 'note_key', 'extra' => '', 'engine' => 'InnoDB']],
			[['idx' => 'by_slug', 'col' => 'slug'], ['idx' => 'by_token', 'col' => 'token']],
		);
		$connection->expects(self::never())->method('lastInsertId');
		$insert = PersistenceCommand::insert('notes', ['slug' => null, 'token' => Expr::raw('UUID()')], ['note_key', 'stamp']);

		$this->expectException(UnsupportedOperationException::class);
		$this->expectExceptionMessage('stable unique key');
		(new Database($connection))->insert($insert);
	}

	public function testNonUniqueColumnCannotIdentifyAnInsertInsideAnExistingTransaction(): void
	{
		$db = $this->sqliteWithoutLastId(false);
		$db->sql("CREATE TABLE app_notes (note_key TEXT PRIMARY KEY DEFAULT '0042', title TEXT)");
		$insert = PersistenceCommand::insert('notes', ['title' => 'draft'], ['note_key']);
		$db->transaction(static function () use ($db, $insert): void {
			$db->sql("INSERT INTO app_notes VALUES ('earlier', 'draft')");
			try {
				$db->insert($insert);
				self::fail('Expected an unverified key to be rejected.');
			} catch (UnsupportedOperationException $failure) {
				self::assertStringContainsString('stable unique key', $failure->getMessage());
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
		$insert = PersistenceCommand::insertDefaults('notes', ['note_key', 'stamp']);
		try {
			$db->insert($insert);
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
