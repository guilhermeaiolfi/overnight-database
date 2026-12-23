<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\ConnectionConfig;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Exception\SchemaException;
use ON\Database\Schema\ForeignKeyAction;
use PHPUnit\Framework\TestCase;

/**
 * Optional real MySQL/MariaDB integration test.
 * Skipped unless ON_DATABASE_TEST_MYSQL_DSN is explicitly configured.
 */
final class MySqlIntegrationTest extends TestCase
{
	use NestedSelectContract;

	private ?Database $db = null;

	/** @var list<string> */
	private array $tablesToCleanup = [];

	protected function setUp(): void
	{
		$dsn = getenv('ON_DATABASE_TEST_MYSQL_DSN');
		if (! is_string($dsn) || trim($dsn) === '') {
			self::markTestSkipped('Set ON_DATABASE_TEST_MYSQL_DSN to run real MySQL integration tests.');
		}

		$user = getenv('ON_DATABASE_TEST_MYSQL_USER');
		$pass = getenv('ON_DATABASE_TEST_MYSQL_PASSWORD');
		$prefix = 'ondb_' . bin2hex(random_bytes(4)) . '_';

		$this->db = Database::connect(new ConnectionConfig(
			dsn: $dsn,
			username: is_string($user) ? $user : null,
			password: is_string($pass) ? $pass : null,
			tablePrefix: $prefix,
		));
	}

	protected function tearDown(): void
	{
		if ($this->db === null) {
			return;
		}

		$schema = $this->db->schema();
		foreach (array_reverse($this->tablesToCleanup) as $table) {
			$schema->table($table)->drop(ifExists: true);
		}
		$this->tablesToCleanup = [];
	}

	public function testNestedSelect(): void
	{
		self::assertNotNull($this->db);
		$this->tablesToCleanup[] = 'scores';
		$this->checkNestedSelect($this->db);
	}

	public function testInsertDefaultsAndNestedRollback(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		$this->tablesToCleanup[] = 'notes';
		$db->schema()->table('notes')->create(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('score')->int()->default(7)->add();
			$t->engine('InnoDB');
		});

		$db->transaction(static function () use ($db): void {
			$insert = PersistenceCommand::insertDefaults('notes');
			$result = $db->execute($insert);
			self::assertSame(1, $result->affectedRows);
			self::assertNotNull($result->generatedId);
			$abort = new \RuntimeException('discard second row');
			try {
				$db->transaction(static function () use ($db, $insert, $abort): void {
					$db->execute($insert);
					throw $abort;
				});
			} catch (\RuntimeException $e) {
				self::assertSame($abort, $e);
			}
			$db->transaction(static fn () => $db->execute($insert));
		});
		self::assertSame([['score' => 7], ['score' => 7]], $db->table('notes')->select('score')->fetchAll());
	}

	public function testMySqlMigrationOptionsRenamesPositioningAndTransactionGuard(): void
	{
		assert($this->db !== null);
		$db = $this->db;
		$schema = $db->schema();

		$this->tablesToCleanup = ['users', 'employee_relationships', 'employees'];

		$schema->table('users')->create(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('name')->string(120)->add();
			$t->forFamily([DatabaseFamily::MySQL, DatabaseFamily::MariaDB], static function ($m): void {
				$m->engine('InnoDB')->charset('utf8mb4')->collation('utf8mb4_unicode_ci');
			});
		});

		$empRel = $schema->table('employee_relationships');
		$empRel->createIfNotExists(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('user_id')->int()->index()->add();
			$t->column('document_number')->string(60)->nullable()->unique()->add();
			$t->column('left_on')->date()->nullable()->add();
			$t->foreignKey('user_id')->references('users', 'id')->onDelete(ForeignKeyAction::CASCADE)->add();
			$t->forFamily([DatabaseFamily::MySQL, DatabaseFamily::MariaDB], static function ($m): void {
				$m->engine('InnoDB')->charset('utf8mb4')->collation('utf8mb4_unicode_ci');
			});
		});

		$meta = $empRel->inspect();
		self::assertNotNull($meta);
		self::assertSame('InnoDB', $meta->engine);
		self::assertSame('utf8mb4_unicode_ci', $meta->collation);

		// Insert a row before widening + renaming column
		$u = $db->table('users')->insert(['name' => 'Ana'])->execute();
		$db->table('employee_relationships')->insert([
			'user_id' => $u->generatedId,
			'document_number' => 'DOC-001',
		])->execute();

		// Rename & widen column with AFTER + add column FIRST
		$empRel->alter(static function ($t): void {
			$t->column('document_number')->string(180)->nullable()->after('left_on')->rename('hiring_doc');
			$t->column('sort_order')->int()->default(0)->first()->add();
		});

		self::assertTrue($empRel->hasColumn('hiring_doc'));
		self::assertFalse($empRel->hasColumn('document_number'));
		self::assertTrue($empRel->hasColumn('sort_order'));

		$row = $db->table('employee_relationships')->select()->fetchOne();
		self::assertSame('DOC-001', $row['hiring_doc'] ?? null);

		// Rename table preserves data
		$empRel->rename('employees');
		self::assertFalse($empRel->exists());
		self::assertTrue($schema->table('employees')->exists());
		self::assertSame(1, $db->table('employees')->select()->count());

		// Guard: DDL inside an active MySQL transaction must be refused before execution
		$db->transaction(static function () use ($schema): void {
			try {
				$schema->table('blocked_in_tx')->create(static function ($t): void {
					$t->column('id')->int()->autoIncrement()->primary()->add();
				});
				self::fail('Expected SchemaException for MySQL DDL inside an active transaction.');
			} catch (SchemaException $e) {
				self::assertStringContainsString('implicit commit', $e->getMessage());
			}
		});
		self::assertFalse($schema->table('blocked_in_tx')->exists());
	}
}
