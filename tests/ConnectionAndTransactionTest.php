<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\Database;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\TransactionException;
use ON\Database\Pdo\PdoConnection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConnectionAndTransactionTest extends TestCase
{
	public function testParameterizedSqlAndFetchHelpers(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, active INTEGER NOT NULL)');

		$affected = $db->sql('INSERT INTO items (name, active) VALUES (?, ?)', ['alpha', true]);
		self::assertSame(1, $affected);

		$db->sql('INSERT INTO items (name, active) VALUES (?, ?)', ['beta', false]);

		$one = $db->fetchOne('SELECT name, active FROM items WHERE name = ?', ['alpha']);
		self::assertSame(['name' => 'alpha', 'active' => 1], $one);

		$all = $db->fetchAll('SELECT name FROM items ORDER BY id ASC');
		self::assertSame([['name' => 'alpha'], ['name' => 'beta']], $all);
	}

	public function testNestedTransactionsWithSavepointRollback(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL)');

		$db->transaction(static function () use ($db): void {
			$db->sql('INSERT INTO notes (body) VALUES (?)', ['outer']);

			try {
				$db->transaction(static function () use ($db): void {
					$db->sql('INSERT INTO notes (body) VALUES (?)', ['inner-rolled-back']);
					throw new RuntimeException('abort inner');
				});
			} catch (RuntimeException) {
				// Expected inner rollback
			}

			$db->sql('INSERT INTO notes (body) VALUES (?)', ['outer-after-inner']);
		});

		$rows = $db->fetchAll('SELECT body FROM notes ORDER BY id ASC');
		self::assertSame([
			['body' => 'outer'],
			['body' => 'outer-after-inner'],
		], $rows);
	}

	public function testTransactionThrowsWhenEndedUnexpectedlyByManualRollback(): void
	{
		$conn = PdoConnection::sqliteMemory();
		$conn->execute('CREATE TABLE logs (id INTEGER PRIMARY KEY AUTOINCREMENT, msg TEXT NOT NULL)');

		$this->expectException(TransactionException::class);
		$this->expectExceptionMessage('ended unexpectedly');

		$conn->transaction(static function () use ($conn): void {
			$conn->execute('INSERT INTO logs (msg) VALUES (?)', ['test']);
			$conn->nativeDriver()->rollBack();
		});
	}

	public function testTransactionThrowsWhenEndedUnexpectedlyByManualCommit(): void
	{
		$conn = PdoConnection::sqliteMemory();
		$conn->execute('CREATE TABLE logs (id INTEGER PRIMARY KEY AUTOINCREMENT, msg TEXT NOT NULL)');

		$this->expectException(TransactionException::class);
		$this->expectExceptionMessage('ended unexpectedly');

		$conn->transaction(static function () use ($conn): void {
			$conn->execute('INSERT INTO logs (msg) VALUES (?)', ['test']);
			$conn->nativeDriver()->commit();
		});
	}

	public function testInvalidSqlThrowsQueryExecutionException(): void
	{
		$db = Database::sqliteMemory();

		$this->expectException(QueryExecutionException::class);
		$db->fetchAll('SELECT * FROM non_existent_table');
	}
}
