<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Query\Write\PersistenceCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GeneratedIdentityTest extends TestCase
{
	public function testReturningUsesTheDeclaredPhysicalIdentity(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::PostgreSQL);
		$connection->expects(self::once())->method('fetchAll')->with(
			'INSERT INTO "notes" DEFAULT VALUES RETURNING "id", "note_key"',
			[],
		)->willReturn([['id' => 900, 'note_key' => '0042']]);
		$connection->expects(self::never())->method('lastInsertId');

		$result = (new Database($connection))->execute(PersistenceCommand::insertDefaults(
			'notes',
			returning: ['id', 'note_key'],
			generatedIdColumn: 'note_key',
		));

		self::assertSame(1, $result->affectedRows);
		self::assertSame('0042', $result->generatedId);
		self::assertSame(['id' => 900, 'note_key' => '0042'], $result->firstRow());
	}

	public function testReturningAnUnrelatedColumnDoesNotConsultTheLastSequence(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::PostgreSQL);
		$connection->expects(self::once())->method('fetchAll')->willReturn([['stamp' => 'inserted']]);
		$connection->expects(self::never())->method('lastInsertId');

		$result = (new Database($connection))->table('notes')->insert(['title' => 'draft'])->returning('stamp')->execute();

		self::assertNull($result->generatedId);
		self::assertSame(['stamp' => 'inserted'], $result->firstRow());
	}

	public function testInsertCanDeclineIdentityLookupWithoutReturning(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->expects(self::once())->method('execute')->with(
			'INSERT INTO `notes` (`note_key`) VALUES (?)',
			[42],
		)->willReturn(1);
		$connection->expects(self::never())->method('lastInsertId');

		$result = (new Database($connection))->execute(PersistenceCommand::insert(
			'notes',
			['note_key' => 42],
			generatedIdColumn: null,
		));

		self::assertSame(1, $result->affectedRows);
		self::assertNull($result->generatedId);
	}

	#[DataProvider('stringIdentities')]
	public function testLastInsertIdPreservesNonCanonicalIntegerStrings(string $identity): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('execute')->willReturn(1);
		$connection->expects(self::once())->method('lastInsertId')->willReturn($identity);

		$result = (new Database($connection))->execute(PersistenceCommand::insertDefaults('notes'));

		self::assertSame($identity, $result->generatedId);
	}

	/** @return iterable<string, array{string}> */
	public static function stringIdentities(): iterable
	{
		yield 'above PHP_INT_MAX' => [(string) PHP_INT_MAX . '0'];
		yield 'leading zeros' => ['0042'];
	}
}
