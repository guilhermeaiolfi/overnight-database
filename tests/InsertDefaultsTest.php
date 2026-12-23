<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use InvalidArgumentException;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Sql\Dialect\MySqlDialect;
use ON\Database\Sql\Dialect\PostgresDialect;
use ON\Database\Sql\Dialect\SqliteDialect;
use ON\Database\Sql\Dialect\SqlServerDialect;
use ON\Database\Sql\SqlWriteCompiler;
use PHPUnit\Framework\TestCase;

final class InsertDefaultsTest extends TestCase
{
	public function testEmptyInsertStillRequiresAnExplicitChoice(): void
	{
		$this->expectException(InvalidArgumentException::class);
		PersistenceCommand::insert('notes', []);
	}

	public function testDefaultValuesUseDialectSyntaxAndPrefix(): void
	{
		foreach ([
			[new SqliteDialect(), ['id'], 'INSERT INTO "x_notes" DEFAULT VALUES RETURNING "id"'],
			[new PostgresDialect(), ['id'], 'INSERT INTO "x_notes" DEFAULT VALUES RETURNING "id"'],
			[new SqlServerDialect(), ['id'], 'INSERT INTO [x_notes] OUTPUT INSERTED.[id] DEFAULT VALUES'],
			[new MySqlDialect(), [], 'INSERT INTO `x_notes` () VALUES ()'],
			[new MySqlDialect(DatabaseFamily::MariaDB), [], 'INSERT INTO `x_notes` () VALUES ()'],
		] as [$dialect, $returning, $sql]) {
			$command = PersistenceCommand::insertDefaults('notes', returning: $returning);
			$fragment = (new SqlWriteCompiler($dialect, 'x_'))->compile($command);
			self::assertSame($sql, $fragment->sql());
			self::assertSame([], $fragment->parameters());
		}
	}

	public function testDatabaseSuppliesTheEntireRow(): void
	{
		$db = Database::sqliteMemory('x_');
		$db->sql("CREATE TABLE x_notes (id INTEGER PRIMARY KEY, token TEXT DEFAULT 'auto')");
		$result = $db->execute(PersistenceCommand::insertDefaults('notes', ['id', 'token']));
		self::assertSame(1, $result->affectedRows);
		self::assertSame(1, $result->generatedId);
		self::assertSame(['id' => 1, 'token' => 'auto'], $result->firstRow());
	}
}
