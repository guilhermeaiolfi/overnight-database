<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Schema\ForeignKeyAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmployeeMigrationAcceptanceTest extends TestCase
{
	/**
	 * @return iterable<string, array{0: string}>
	 */
	public static function parentColumnVariants(): iterable
	{
		yield 'modern parent_id column' => ['parent_id'];
		yield 'legacy parent column' => ['parent'];
	}

	#[DataProvider('parentColumnVariants')]
	public function testEmployeeRelationshipsMigrationUpRepeatCascadeAndDown(string $parentColumn): void
	{
		$db = Database::sqliteMemory(tablePrefix: 'app_');
		$schema = $db->schema();

		$schema->table('users')->create(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('name')->string(120)->add();
		});

		$schema->table('acl_resources')->create(static function ($t) use ($parentColumn): void {
			$t->column('id')->string(100)->primary()->add();
			$t->column('name')->string(150)->add();
			$t->column($parentColumn)->string(100)->nullable()->add();
		});

		$schema->table('acl_resource_action')->create(static function ($t): void {
			$t->column('resource_id')->string(100)->add();
			$t->column('action_id')->string(50)->add();
			$t->primaryKey(['resource_id', 'action_id']);
		});

		// Pre-existing unrelated ACL data that must survive down()
		$db->table('acl_resources')->insert([
			'id' => 'module:finance',
			'name' => 'Financeiro',
			$parentColumn => null,
		])->execute();
		$db->table('acl_resource_action')->insert([
			'resource_id' => 'module:finance',
			'action_id' => 'read',
		])->execute();

		$up = static function (Database $db): void {
			$schema = $db->schema();

			$schema->table('employee_relationships')->createIfNotExists(static function ($t): void {
				$t->column('id')->int()->autoIncrement()->primary()->add();
				$t->column('user_id')->int()->index()->add();
				$t->column('employment_type')->string(50)->add();
				$t->column('active')->bool()->default(true)->index()->add();
				$t->column('left_on')->date()->nullable()->add();
				$t->column('document_number')->string(120)->nullable()->add();
				$t->column('createdon')->datetime()->add();
				$t->column('modifiedon')->datetime()->nullable()->add();
				$t->foreignKey('user_id')->references('users', 'id')->onDelete(ForeignKeyAction::CASCADE)->add();
				$t->forFamily([DatabaseFamily::MySQL, DatabaseFamily::MariaDB], static function ($m): void {
					$m->engine('InnoDB')->charset('utf8mb4')->collation('utf8mb4_unicode_ci');
				});
			});

			$parentCol = $schema->table('acl_resources')->hasColumn('parent_id') ? 'parent_id' : 'parent';

			$resources = $db->table('acl_resources');
			if (! $resources->select()->where($resources->id->eq('module:employee'))->exists()) {
				$resources->insert([
					'id' => 'module:employee',
					'name' => 'Módulo Funcionários',
					$parentCol => null,
				])->execute();
			}

			$actions = $db->table('acl_resource_action');
			foreach (['create', 'read', 'write'] as $action) {
				if (! $actions->select()->where($actions->resource_id->eq('module:employee'), $actions->action_id->eq($action))->exists()) {
					$actions->insert([
						'resource_id' => 'module:employee',
						'action_id' => $action,
					])->execute();
				}
			}
		};

		$down = static function (Database $db): void {
			$actions = $db->table('acl_resource_action');
			$actions->delete()->where($actions->resource_id->eq('module:employee'))->execute();

			$resources = $db->table('acl_resources');
			$resources->delete()->where($resources->id->eq('module:employee'))->execute();

			$db->schema()->table('employee_relationships')->drop(ifExists: true);
		};

		// Run up() twice to ensure idempotency
		$up($db);
		$up($db);

		$empSchema = $schema->table('employee_relationships');
		self::assertTrue($empSchema->exists());
		self::assertTrue($empSchema->hasIndex('app_employee_relationships_user_id_index'));
		self::assertTrue($empSchema->hasIndex('app_employee_relationships_active_index'));
		self::assertTrue($empSchema->hasForeignKey('app_employee_relationships_user_id_fk'));
		self::assertSame(2, $db->table('acl_resources')->select()->count());
		self::assertSame(4, $db->table('acl_resource_action')->select()->count());

		// Verify FK ON DELETE CASCADE
		$user = $db->table('users')->insert(['name' => 'João'])->returning('id')->execute();
		$db->table('employee_relationships')->insert([
			'user_id' => $user->generatedId,
			'employment_type' => 'clt',
			'active' => true,
			'createdon' => '2026-04-24 12:00:00',
		])->execute();
		self::assertSame(1, $db->table('employee_relationships')->select()->count());

		$users = $db->table('users');
		$users->delete()->where($users->id->eq($user->generatedId))->execute();
		self::assertSame(0, $db->table('employee_relationships')->select()->count());

		// Run down() and verify unrelated ACL rows remain intact
		$down($db);

		self::assertFalse($empSchema->exists());
		self::assertSame(1, $db->table('acl_resources')->select()->count());
		self::assertSame(
			'module:finance',
			$db->table('acl_resources')->select()->fetchOne()['id'] ?? null,
		);
		self::assertSame(1, $db->table('acl_resource_action')->select()->count());
		self::assertSame(
			'module:finance',
			$db->table('acl_resource_action')->select()->fetchOne()['resource_id'] ?? null,
		);
	}
}
