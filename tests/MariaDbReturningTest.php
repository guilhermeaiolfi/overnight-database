<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expr;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Sql\Dialect\Capability;
use ON\Database\Sql\Dialect\DialectFactory;
use ON\Database\Sql\SqlWriteCompiler;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MariaDbReturningTest extends TestCase
{
	/** @return iterable<string, array{?string, DatabaseFamily, bool, bool, bool, ?bool}> */
	public static function serverVersions(): iterable
	{
		yield 'before DELETE support' => ['10.0.4-MariaDB', DatabaseFamily::MariaDB, false, false, false, null];
		yield 'first DELETE support' => ['10.0.5-MariaDB', DatabaseFamily::MariaDB, false, false, true, null];
		yield 'before INSERT support' => ['5.5.5-10.4.33-MariaDB', DatabaseFamily::MariaDB, false, false, true, null];
		yield 'first INSERT support' => ['5.5.5-10.5.0-MariaDB', DatabaseFamily::MariaDB, true, false, true, null];
		yield 'before UPDATE support' => ['13.0.0-MariaDB', DatabaseFamily::MariaDB, true, false, true, null];
		yield 'first UPDATE support' => ['13.0.1-MariaDB', DatabaseFamily::MariaDB, true, true, true, null];
		yield 'compatibility prefix and package suffix' => [
			'5.5.5-13.0.1-MariaDB-0+deb12u1', DatabaseFamily::MariaDB, true, true, true, null,
		];
		yield 'unparseable MariaDB version' => ['unknown-MariaDB', DatabaseFamily::MariaDB, false, false, false, null];
		yield 'incomplete MariaDB version' => ['13.0-MariaDB', DatabaseFamily::MariaDB, false, false, false, null];
		yield 'absent version on mysql driver' => [null, DatabaseFamily::MySQL, false, false, false, null];
		yield 'MySQL version above MariaDB threshold' => ['13.0.1-MySQL', DatabaseFamily::MySQL, false, false, false, null];
		yield 'INSERT disabled on newer MariaDB' => ['13.0.1-MariaDB', DatabaseFamily::MariaDB, false, true, true, false];
		yield 'INSERT enabled on older MariaDB' => ['10.0.4-MariaDB', DatabaseFamily::MariaDB, true, false, false, true];
		yield 'INSERT enabled on MySQL' => ['8.4.3-MySQL', DatabaseFamily::MySQL, true, false, false, true];
	}

	#[DataProvider('serverVersions')]
	public function testReturningCapabilitiesFollowTheConnectedServer(
		?string $version,
		DatabaseFamily $family,
		bool $insert,
		bool $update,
		bool $delete,
		?bool $insertOverride,
	): void {
		$dialect = $this->database($version, $insertOverride)->dialect();

		self::assertSame($family, $dialect->family());
		self::assertSame($insert, $dialect->supports(Capability::InsertReturning), 'INSERT');
		self::assertSame($update, $dialect->supports(Capability::UpdateReturning), 'UPDATE');
		self::assertSame($delete, $dialect->supports(Capability::DeleteReturning), 'DELETE');
	}

	public function testMariaDbWithoutServerMetadataKeepsFamilyDefaults(): void
	{
		$connection = $this->createStub(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MariaDB);

		foreach ([DialectFactory::forFamily(DatabaseFamily::MariaDB), DialectFactory::forConnection($connection)] as $dialect) {
			self::assertTrue($dialect->supports(Capability::InsertReturning));
			self::assertFalse($dialect->supports(Capability::UpdateReturning));
			self::assertFalse($dialect->supports(Capability::DeleteReturning));
		}
	}

	/** @return iterable<string, array{PersistenceCommand, string, list<int|string>, string, string}> */
	public static function writeCommands(): iterable
	{
		$conditions = new ConditionList();
		$conditions->add(Expr::column('id')->eq(5));

		yield 'INSERT' => [
			PersistenceCommand::insert('app.users', ['name' => 'Ana'], returning: ['id']),
			'INSERT INTO `app`.`on_users` (`name`) VALUES (?) RETURNING `id`',
			['Ana'], '10.5.0-MariaDB', '10.4.33-MariaDB',
		];
		yield 'UPDATE' => [
			PersistenceCommand::update('app.users', ['name' => 'Ana'], $conditions, returning: ['id', 'name']),
			'UPDATE `app`.`on_users` SET `name` = ? WHERE `id` = ? RETURNING `id`, `name`',
			['Ana', 5], '13.0.1-MariaDB', '13.0.0-MariaDB',
		];
		yield 'DELETE' => [
			PersistenceCommand::delete('app.users', $conditions, returning: ['*']),
			'DELETE FROM `app`.`on_users` WHERE `id` = ? RETURNING *',
			[5], '10.0.5-MariaDB', '10.0.4-MariaDB',
		];
	}

	/** @param list<int|string> $expectedParameters */
	#[DataProvider('writeCommands')]
	public function testCompilationAtEachReturningVersionBoundary(
		PersistenceCommand $command,
		string $expectedSql,
		array $expectedParameters,
		string $supportedVersion,
		string $unsupportedVersion,
	): void {
		$compiler = new SqlWriteCompiler($this->database($supportedVersion)->dialect(), 'on_');
		$fragment = $compiler->compile($command);
		self::assertSame($expectedSql, $fragment->sql());
		self::assertSame($expectedParameters, $fragment->parameters());

		$compiler = new SqlWriteCompiler($this->database($unsupportedVersion)->dialect(), 'on_');
		$this->expectException(UnsupportedOperationException::class);
		$compiler->compile($command);
	}

	private function database(?string $version, ?bool $insertOverride = null): Database
	{
		$pdo = $this->createStub(PDO::class);
		$pdo->method('getAttribute')->willReturnMap([
			[PDO::ATTR_DRIVER_NAME, 'mysql'],
			[PDO::ATTR_SERVER_VERSION, $version],
		]);

		return Database::fromPdo($pdo, insertReturning: $insertOverride);
	}
}
