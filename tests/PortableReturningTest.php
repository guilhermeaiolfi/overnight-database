<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteIdentity;
use PHPUnit\Framework\TestCase;

final class PortableReturningTest extends TestCase
{
	public function testInsertAndDeleteWithoutProjectionSkipAllReadbackWork(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		foreach (['fetchAll', 'fetchOne', 'transaction', 'isInTransaction', 'lastInsertId'] as $method) {
			$connection->expects(self::never())->method($method);
		}
		$connection->expects(self::exactly(2))->method('execute')->willReturn(1);
		$db = new Database($connection);
		$insert = PersistenceCommand::insert('images', ['id' => 1], generatedIdColumn: null);
		self::assertNull($db->execute($insert)->matchedRows);
		self::assertSame([], $db->table('images')->where('id', 1)->delete()->execute()->rows);
	}

	public function testNativeDeleteRequiresOnlyOneStatement(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::PostgreSQL);
		$connection->expects(self::never())->method('transaction');
		$connection->expects(self::never())->method('fetchOne');
		$connection->expects(self::once())->method('fetchAll')
			->with('DELETE FROM "images" WHERE "news_id" = ? RETURNING "path"', [10])
			->willReturn([['path' => 'a']]);
		$db = new Database($connection);
		$result = $db->table('images')->where('news_id', 10)->delete()->returning('path')->execute();
		self::assertSame([['path' => 'a']], $result->rows);
		self::assertSame(1, $result->matchedRows);
	}

	public function testNativeDeleteDoesNotNeedAKeyAndKeepsOnlyTheRequestedPreimages(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE images (id INTEGER, news_id INTEGER, status TEXT, path TEXT)');
		$db->sql("INSERT INTO images VALUES (1,10,'new','a'), (2,10,'old','b'), (3,11,'new','c')");
		$db->sql('CREATE TRIGGER keep BEFORE DELETE ON images WHEN OLD.id=2 BEGIN SELECT RAISE(IGNORE); END');
		$table = $db->table('images');
		$result = $table->where('news_id', 10)->delete()->returning('id', 'status', 'path')->execute();
		self::assertSame([['id' => 1, 'status' => 'new', 'path' => 'a']], $result->rows);
		self::assertSame(1, $result->matchedRows);
		self::assertSame(2, $table->select()->count());

		try {
			$table->where('news_id', 11)->delete()->returning('missing')->execute();
			self::fail('An unknown column must not become a SQLite string literal.');
		} catch (QueryExecutionException) {
			self::assertSame([2, 3], array_column($db->fetchAll('SELECT id FROM images ORDER BY id'), 'id'));
		}
	}

	public function testAttachedDatabaseAndCompositeGeneratedKeyWithImmediateTriggers(): void
	{
		$db = Database::sqliteMemory('app_');
		$db->sql("ATTACH DATABASE ':memory:' AS audit");
		$db->sql("CREATE TABLE audit.app_notes (a TEXT DEFAULT '001', b INTEGER, title TEXT, PRIMARY KEY(a,b))");
		$db->sql("CREATE TRIGGER audit.normalize AFTER INSERT ON app_notes BEGIN
			UPDATE app_notes SET title = upper(NEW.title) WHERE a = NEW.a AND b = NEW.b; END");
		$db->sql("CREATE TRIGGER audit.mark AFTER UPDATE ON app_notes WHEN NEW.title='done' BEGIN
			UPDATE app_notes SET title = 'DONE' WHERE a = NEW.a AND b = NEW.b; END");
		$table = $db->table('audit.notes');
		$result = $table->insert(['b' => 2, 'title' => 'new'])->returning('title')->execute();
		self::assertSame([['title' => 'NEW']], $result->rows);
		self::assertNull($result->generatedId);
		$command = $table->where('title', 'NEW')->update(['title' => 'done'])->returning('title')->toCommand();
		self::assertSame([['title' => 'DONE']], $db->execute($command)->rows);
		self::assertSame(0, $db->execute($command)->matchedRows);
		$this->expectException(UnsafeWriteException::class);
		$table->update(['A' => '2'])->all()->returning('title')->execute();
	}

	public function testExplicitMetadataWorksWithoutPrimaryKeyAndMissingMetadataFailsClosed(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (slug TEXT UNIQUE NOT NULL, state INTEGER)');
		$db->sql("INSERT INTO notes VALUES ('001', 1)");
		$command = $db->table('notes')->update(['state' => 2])->all()->returning('state')->toCommand();
		try {
			$db->execute($command);
			self::fail('A unique identity must be established before writing.');
		} catch (UnsupportedOperationException) {
			self::assertSame([['state' => 1]], $db->fetchAll('SELECT state FROM notes'));
		}
		self::assertSame([['state' => 2]], $db->execute($command->withIdentity(new WriteIdentity(['slug'])))->rows);
	}

	public function testEvenIdentityOnlyInsertVerifiesTheStoredKeyInsideASavepoint(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TRIGGER move AFTER INSERT ON notes WHEN NEW.id=2 BEGIN UPDATE notes SET id=3 WHERE id=2; END');
		$db->transaction(static function () use ($db): void {
			$db->sql('INSERT INTO notes VALUES (1)');
			try {
				$db->execute(PersistenceCommand::insertDefaults('notes', ['id']));
				self::fail('A moved key must abort the insert.');
			} catch (UnsafeWriteException) {
				self::assertTrue($db->connection()->isInTransaction());
			}
		});
		self::assertSame([['id' => 1]], $db->fetchAll('SELECT * FROM notes'));
	}

	public function testLockedDeleteVerifiesCountAndUsesOnlyTheLockedKeys(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->expects(self::once())->method('transaction')->willReturnCallback(static fn (callable $work) => $work());
		$connection->expects(self::once())->method('fetchAll')->with(
			'SELECT `images`.`path`, `images`.`id` FROM `images` WHERE `images`.`news_id` = ? ORDER BY `images`.`id` ASC FOR UPDATE',
			[10],
		)->willReturn([['id' => 1, 'path' => 'a'], ['id' => 3, 'path' => 'b']]);
		$connection->expects(self::once())->method('execute')->with(
			'DELETE FROM `images` WHERE `news_id` = ? AND `id` IN (?, ?)', [10, 1, 3],
		)->willReturn(1);
		$db = new Database($connection);
		$command = $db->table('images')->where('news_id', 10)->delete()->returning('path')->toCommand();
		$this->expectException(UnsafeWriteException::class);
		$db->execute($command->withIdentity(new WriteIdentity(['id'])));
	}
}
