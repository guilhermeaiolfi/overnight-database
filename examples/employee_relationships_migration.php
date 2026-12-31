<?php

declare(strict_types=1);

/**
 * Demonstração autoral executável em SQLite (:memory:) espelhando a migração de vínculos
 * de funcionários + seeds repetíveis de ACL + rollback (down) sem afetar linhas alheias.
 *
 * Execute com: composer demo
 */

require __DIR__ . '/../vendor/autoload.php';

use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Schema\ForeignKeyAction;

$runScenario = static function (string $parentColumnName): void {
	echo "=== Cenário com coluna ACL '{$parentColumnName}' ===" . PHP_EOL;

	$db = Database::sqliteMemory(tablePrefix: 'app_');
	$schema = $db->schema();

	// Tabelas pré-existentes no sistema
	$schema->table('users')->create(static function ($t): void {
		$t->column('id')->int()->autoIncrement()->primary()->add();
		$t->column('name')->string(120)->add();
	});

	$schema->table('acl_resources')->create(static function ($t) use ($parentColumnName): void {
		$t->column('id')->string(100)->primary()->add();
		$t->column('name')->string(150)->add();
		$t->column($parentColumnName)->string(100)->nullable()->add();
	});

	$schema->table('acl_resource_action')->create(static function ($t): void {
		$t->column('resource_id')->string(100)->add();
		$t->column('action_id')->string(50)->add();
		$t->primaryKey(['resource_id', 'action_id']);
	});

	// Dados alheios já existentes que NÃO podem ser afetados pelo rollback
	$db->table('acl_resources')->insert([
		'id' => 'module:finance',
		'name' => 'Módulo Financeiro',
		$parentColumnName => null,
	])->execute();

	$db->table('acl_resource_action')->insert([
		'resource_id' => 'module:finance',
		'action_id' => 'read',
	])->execute();

	// Função UP da migração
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

			$t->foreignKey('user_id')
				->references('users', 'id')
				->onDelete(ForeignKeyAction::CASCADE)
				->add();

			$t->forFamily([DatabaseFamily::MySQL, DatabaseFamily::MariaDB], static function ($m): void {
				$m->engine('InnoDB')
					->charset('utf8mb4')
					->collation('utf8mb4_unicode_ci');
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
			$exists = $actions->select()
				->where(
					$actions->resource_id->eq('module:employee'),
					$actions->action_id->eq($action),
				)
				->exists();

			if (! $exists) {
				$actions->insert([
					'resource_id' => 'module:employee',
					'action_id' => $action,
				])->execute();
			}
		}
	};

	// Função DOWN da migração
	$down = static function (Database $db): void {
		$actions = $db->table('acl_resource_action');
		$actions->delete()
			->where($actions->resource_id->eq('module:employee'))
			->execute();

		$resources = $db->table('acl_resources');
		$resources->delete()
			->where($resources->id->eq('module:employee'))
			->execute();

		$db->schema()->table('employee_relationships')->drop(ifExists: true);
	};

	// Executa UP duas vezes para validar idempotência dos seeds e createIfNotExists
	$up($db);
	$up($db);

	$resourceCount = $db->table('acl_resources')->select()->count();
	$actionCount = $db->table('acl_resource_action')->select()->count();
	echo sprintf("Após 2x UP: tabela existe=%s, acl_resources=%d, acl_resource_action=%d\n",
		$schema->table('employee_relationships')->exists() ? 'sim' : 'não',
		$resourceCount,
		$actionCount,
	);

	// Verifica FK ON DELETE CASCADE
	$user = $db->table('users')->insert(['name' => 'Maria'])->returning('id')->execute();
	$db->table('employee_relationships')->insert([
		'user_id' => $user->generatedId,
		'employment_type' => 'clt',
		'active' => true,
		'createdon' => '2026-04-24 12:00:00',
	])->execute();

	$db->table('users')->delete()->where($db->table('users')->id->eq($user->generatedId))->execute();
	$remainingRel = $db->table('employee_relationships')->select()->count();
	echo "Após DELETE do usuário (FK CASCADE): vínculos restantes={$remainingRel}\n";

	// Executa DOWN e confirma preservação dos dados alheios
	$down($db);
	$remainingResources = $db->table('acl_resources')->select()->fetchAll();
	$remainingActions = $db->table('acl_resource_action')->select()->fetchAll();

	echo sprintf(
		"Após DOWN: tabela existe=%s, recursos preservados=%d (%s), ações preservadas=%d\n\n",
		$schema->table('employee_relationships')->exists() ? 'sim' : 'não',
		count($remainingResources),
		(string) ($remainingResources[0]['id'] ?? 'nenhum'),
		count($remainingActions),
	);
};

$runScenario('parent_id');
$runScenario('parent');
