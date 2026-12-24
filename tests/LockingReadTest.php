<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedOperationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LockingReadTest extends TestCase
{
	#[DataProvider('lockingDialects')]
	public function testLockAppliesToOneExecutionAndPreservesBindings(DatabaseFamily $family): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn($family);
		$connection->method('isInTransaction')->willReturn(true);
		$table = (new Database($connection))->table('notes', 'n');
		$query = $table->select('id')->where($table->field('id')->eq(42), 'scope:id');
		$sql = $query->toSql()->sql();
		$connection->expects(self::once())->method('fetchAll')
			->with($sql . ' FOR UPDATE', [42])->willReturn([['id' => 42]]);
		$connection->expects(self::never())->method('fetchOne');

		self::assertSame([['id' => 42]], $query->fetchAllForUpdate());
		self::assertSame($sql, $query->toSql()->sql());
	}

	/** @return iterable<array{DatabaseFamily}> */
	public static function lockingDialects(): iterable
	{
		yield [DatabaseFamily::PostgreSQL];
		yield [DatabaseFamily::MySQL];
		yield [DatabaseFamily::MariaDB];
	}

	public function testUnknownTransactionStateRefusesTheRead(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('isInTransaction')->willReturn(null);
		$connection->expects(self::never())->method('fetchAll');
		$this->expectException(UnsupportedOperationException::class);
		(new Database($connection))->table('notes')->select()->fetchAllForUpdate();
	}

	public function testDistinctIsRejectedBeforeExecution(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MariaDB);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->expects(self::never())->method('fetchAll');
		$this->expectException(UnsupportedOperationException::class);
		(new Database($connection))->table('notes')->select('id')->distinct()->fetchAllForUpdate();
	}

	public function testSqliteNeverFallsBackToAnUnlockedRead(): void
	{
		$db = Database::sqliteMemory();
		$this->expectException(UnsupportedOperationException::class);
		$db->transaction(static fn () => $db->table('notes')->select()->fetchAllForUpdate());
	}
}
