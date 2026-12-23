<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedDialectException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Schema\Builder\TableBlueprint;
use ON\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Database\Schema\ForeignKeyAction;
use ON\Database\Sql\Dialect\DialectFactory;
use ON\Database\Sql\SqlWriteCompiler;
use PHPUnit\Framework\TestCase;

final class DialectCompilationTest extends TestCase
{
	public function testMySqlCreateTableWithInnoDbCharsetCollationFkUnsignedAndRawTypes(): void
	{
		$dialect = DialectFactory::forFamily(DatabaseFamily::MySQL);
		$compiler = DdlCompilerFactory::forDialect($dialect);

		$bp = TableBlueprint::forCreate('employee_relationships', 'app_', DatabaseFamily::MySQL);
		$bp->column('id')->int()->autoIncrement()->primary()->add();
		$bp->column('user_id')->unsigned()->int()->index()->add();
		$bp->column('employment_type')->string(50)->add();
		$bp->column('active')->bool()->default(true)->index()->add();
		$bp->column('legacy_ratio')->raw('FLOAT')->nullable()->add();
		$bp->column('notes')->raw('LONGTEXT')->nullable()->add();
		$bp->foreignKey('user_id')->references('users', 'id')->onDelete(ForeignKeyAction::CASCADE)->add();
		$bp->forFamily([DatabaseFamily::MySQL, DatabaseFamily::MariaDB], static function ($m): void {
			$m->engine('InnoDB')
				->charset('utf8mb4')
				->collation('utf8mb4_unicode_ci');
		});

		$plan = $compiler->compileCreate($bp->toTableSchema(), ifNotExists: true);
		$sql = $plan->sqlStatements()[0];

		self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS `app_employee_relationships` (', $sql);
		self::assertStringContainsString('`id` INT NOT NULL AUTO_INCREMENT', $sql);
		self::assertStringContainsString('`user_id` INT UNSIGNED NOT NULL', $sql);
		self::assertStringContainsString('`active` TINYINT(1) NOT NULL DEFAULT 1', $sql);
		self::assertStringContainsString('`legacy_ratio` FLOAT NULL', $sql);
		self::assertStringContainsString('`notes` LONGTEXT NULL', $sql);
		self::assertStringContainsString('INDEX `app_employee_relationships_user_id_index` (`user_id`)', $sql);
		self::assertStringContainsString('CONSTRAINT `app_employee_relationships_user_id_fk` FOREIGN KEY (`user_id`) REFERENCES `app_users` (`id`) ON DELETE CASCADE', $sql);
		self::assertStringEndsWith('ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $sql);
	}

	public function testMySqlRenamesChangeAndColumnPositioning(): void
	{
		$dialect = DialectFactory::forFamily(DatabaseFamily::MySQL);
		$compiler = DdlCompilerFactory::forDialect($dialect);

		$bp = TableBlueprint::forAlter('employees', '', DatabaseFamily::MySQL);
		$bp->column('parent')->rename('parent_id');
		$bp->column('document_number')->string(255)->nullable()->after('left_on')->rename('hiring_doc');
		$bp->column('employment_type')->string(80)->change();
		$bp->column('sort_order')->int()->default(0)->first()->add();

		$sqls = [
			...$compiler->compileRename('employee_relationships', 'employees')->sqlStatements(),
			...$compiler->compileAlter($bp->toAlteration())->sqlStatements(),
		];

		self::assertSame([
			'RENAME TABLE `employee_relationships` TO `employees`',
			'ALTER TABLE `employees` RENAME COLUMN `parent` TO `parent_id`',
			'ALTER TABLE `employees` CHANGE COLUMN `document_number` `hiring_doc` VARCHAR(255) NULL AFTER `left_on`',
			'ALTER TABLE `employees` MODIFY COLUMN `employment_type` VARCHAR(80) NOT NULL',
			'ALTER TABLE `employees` ADD COLUMN `sort_order` INT NOT NULL DEFAULT 0 FIRST',
		], $sqls);
	}

	public function testPostgresWriteReturningAndOnConflict(): void
	{
		$dialect = DialectFactory::forFamily(DatabaseFamily::PostgreSQL);
		$compiler = new SqlWriteCompiler($dialect, 'app_');

		$ins = $compiler->compile(PersistenceCommand::insert(
			'acl_resource_action',
			['resource_id' => 'module:employee', 'action_id' => 'read'],
			returning: ['resource_id'],
			conflictColumns: ['resource_id', 'action_id'],
		));

		self::assertSame(
			'INSERT INTO "app_acl_resource_action" ("resource_id", "action_id") VALUES (?, ?) ON CONFLICT ("resource_id", "action_id") DO NOTHING RETURNING "resource_id"',
			$ins->sql(),
		);
		self::assertSame(['module:employee', 'read'], $ins->parameters());
	}

	public function testMySqlAndMariaDbWriteLimitsAreExplicit(): void
	{
		$mysql = new SqlWriteCompiler(DialectFactory::forFamily(DatabaseFamily::MySQL));
		$mariadb = new SqlWriteCompiler(DialectFactory::forFamily(DatabaseFamily::MariaDB));

		$mariaIns = $mariadb->compile(PersistenceCommand::insert('users', ['name' => 'Ana'], returning: ['id']));
		self::assertSame('INSERT INTO `users` (`name`) VALUES (?) RETURNING `id`', $mariaIns->sql());

		try {
			$mysql->compile(PersistenceCommand::insert('users', ['name' => 'Ana'], returning: ['id']));
			self::fail('Expected UnsupportedOperationException for MySQL INSERT RETURNING.');
		} catch (UnsupportedOperationException) {
			// expected
		}

		$this->expectException(UnsupportedOperationException::class);
		$mysql->compile(PersistenceCommand::insert('users', ['name' => 'Ana'], conflictColumns: ['name']));
	}

	public function testSqlServerOutputClauseAndUnsupportedDdl(): void
	{
		$dialect = DialectFactory::forFamily(DatabaseFamily::SqlServer);
		$writeCompiler = new SqlWriteCompiler($dialect, 'app_');

		$conditions = new ConditionList();
		$conditions->add((new ColumnExpr('id'))->eq(5));

		$del = $writeCompiler->compile(PersistenceCommand::delete('users', $conditions, returning: ['id']));
		self::assertSame('DELETE FROM [app_users] OUTPUT DELETED.[id] WHERE [id] = ?', $del->sql());
		self::assertSame([5], $del->parameters());

		$this->expectException(UnsupportedDialectException::class);
		DdlCompilerFactory::forDialect($dialect);
	}
}
