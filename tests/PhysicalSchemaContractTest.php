<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use InvalidArgumentException;
use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedDialectException;
use ON\Database\Schema\Introspector\SchemaIntrospectorFactory;
use ON\Database\Schema\SchemaNaming;
use ON\Database\Schema\StorageType;
use PHPUnit\Framework\TestCase;

/** Physical schema cases from overnight-data 251502cc (MIT). */
final class PhysicalSchemaContractTest extends TestCase
{
	public function testAutoIncrementIsAKeywordOutsideQuotedIdentifiersAndLiterals(): void
	{
		$db = Database::sqliteMemory();
		$db->sql("CREATE TABLE notes (id INTEGER PRIMARY KEY NOT NULL, \"autoincrement\" TEXT NOT NULL DEFAULT 'autoincrement')");
		$db->sql("CREATE TABLE labels (id INTEGER PRIMARY KEY, label TEXT DEFAULT 'PRIMARY KEY AUTOINCREMENT')");
		$db->sql('CREATE TABLE generated (id INTEGER PRIMARY KEY ON CONFLICT ABORT AUTOINCREMENT)');
		self::assertFalse($db->schema()->table('notes')->inspect()?->getColumn('id')?->autoIncrement);
		self::assertFalse($db->schema()->table('labels')->inspect()?->getColumn('id')?->autoIncrement);
		self::assertTrue($db->schema()->table('generated')->inspect()?->getColumn('id')?->autoIncrement);
	}

	public function testSchemaNamingTruncatesLongIdentifiersDeterministically(): void
	{
		$table = 'very_long_enterprise_resource_allocation_schedule_entries';
		$columns = ['organization_department_id', 'fiscal_reporting_period_code'];
		$name = SchemaNaming::indexName($table, $columns, true);
		self::assertSame(63, strlen($name));
		self::assertSame($name, SchemaNaming::indexName($table, $columns, true));
		self::assertNotSame($name, SchemaNaming::indexName($table, $columns));
		self::assertNotSame($name, SchemaNaming::foreignKeyName($table, $columns));
		self::assertSame('notes_id_index', SchemaNaming::indexName('notes', ['id']));
		$unicode = SchemaNaming::foreignKeyName('x' . str_repeat('á', 30), $columns);
		self::assertLessThanOrEqual(63, strlen($unicode));
		self::assertSame(1, preg_match('//u', $unicode));
	}

	public function testSqlServerIntrospectionFailsExplicitly(): void
	{
		$connection = $this->createStub(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::SqlServer);
		$this->expectException(UnsupportedDialectException::class);
		SchemaIntrospectorFactory::forConnection($connection);
	}

	public function testInvalidDecimalScaleIsRejected(): void
	{
		$this->expectException(InvalidArgumentException::class);
		StorageType::decimal(2, 3);
	}

	public function testInPlaceAddColumnAndIndexPreserveDataAndPrefix(): void
	{
		$db = Database::sqliteMemory('app_');
		$schema = $db->schema()->table('users');
		$schema->create(static function ($t): void {
			$t->column('id')->int()->primary()->add();
			$t->column('email')->string(80)->add();
		});
		$db->table('users')->insert(['id' => 1, 'email' => 'ada@example.com'])->execute();
		$schema->alter(static function ($t): void {
			$t->column('active')->int()->default(1)->index()->add();
		});
		self::assertNotNull($schema->inspect()?->findIndexOn(['active']));
		self::assertSame(['email' => 'ada@example.com', 'active' => 1], $db->fetchOne('SELECT email, active FROM app_users'));
	}
}
