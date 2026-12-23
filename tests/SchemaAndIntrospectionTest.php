<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\SchemaException;
use ON\Database\Exception\UnsupportedDialectException;
use ON\Database\Schema\Builder\SchemaBuilder;
use ON\Database\Schema\ForeignKeyAction;
use ON\Database\Schema\Introspector\SchemaIntrospectorInterface;
use ON\Database\Schema\TableSchema;
use PHPUnit\Framework\TestCase;

final class SchemaAndIntrospectionTest extends TestCase
{
	public function testCreateAlterRenameDropAndImmediateInspectionOnSqlite(): void
	{
		$db = Database::sqliteMemory(tablePrefix: 'app_');
		$schema = $db->schema();

		$schema->table('users')->create(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('name')->string(100)->add();
		});

		$articles = $schema->table('articles');
		$articles->createIfNotExists(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('user_id')->int()->index()->add();
			$t->column('title')->string(150)->add();
			$t->foreignKey('user_id')->references('users', 'id')->onDelete(ForeignKeyAction::CASCADE)->add();
			$t->forFamily([DatabaseFamily::MySQL, DatabaseFamily::MariaDB], static function ($m): void {
				$m->engine('InnoDB')->charset('utf8mb4')->collation('utf8mb4_unicode_ci');
			});
		});

		// Immediate inspection after DDL (prefix-aware)
		self::assertTrue($articles->exists());
		self::assertTrue($schema->hasTable('articles'));
		self::assertTrue($articles->hasColumn('title'));
		self::assertFalse($articles->hasColumn('body'));
		self::assertTrue($articles->hasPrimaryKey());
		self::assertTrue($articles->hasIndex('app_articles_user_id_index'));
		self::assertTrue($articles->hasForeignKey('app_articles_user_id_fk'));

		// Calling createIfNotExists again skips without reconciling existing table
		$noopPlan = $articles->createIfNotExists(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('never_added')->string(50)->add();
		});
		self::assertTrue($noopPlan->isEmpty());
		self::assertFalse($articles->hasColumn('never_added'));

		// Alter table using the exact same unified column API
		$articles->alter(static function ($t): void {
			$t->column('body')->text()->nullable()->add();
			$t->column('slug')->string(120)->nullable()->unique()->add();
			$t->column('title')->rename('headline');
			$t->index('headline')->name('idx_articles_headline')->add();
		});

		self::assertTrue($articles->hasColumn('body'));
		self::assertTrue($articles->hasColumn('slug'));
		self::assertTrue($articles->hasIndex('app_articles_slug_unique'));
		self::assertTrue($articles->hasColumn('headline'));
		self::assertFalse($articles->hasColumn('title'));
		self::assertTrue($articles->hasIndex('idx_articles_headline'));

		// Rename table
		$articles->rename('posts');
		self::assertFalse($articles->exists());
		self::assertTrue($schema->table('posts')->exists());
		self::assertTrue($schema->table('posts')->hasColumn('headline'));

		// Drop table
		$schema->table('posts')->drop();
		self::assertFalse($schema->table('posts')->exists());
		self::assertTrue($schema->table('posts')->drop(ifExists: true)->isEmpty());
	}

	public function testBlueprintValidationRejectsInvalidDeclarationsBeforeAnyDdl(): void
	{
		$db = Database::sqliteMemory();
		$schema = $db->schema();
		$items = $schema->table('items');
		$items->create(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('code')->string(50)->add();
		});

		// 1. Missing terminal action
		try {
			$items->alter(static function ($t): void {
				$t->column('orphan')->string(50);
			});
			self::fail('Expected SchemaException for column without terminal action.');
		} catch (SchemaException $e) {
			self::assertStringContainsString('without a terminal action', $e->getMessage());
		}

		// 2. Double terminal action
		try {
			$items->alter(static function ($t): void {
				$col = $t->column('extra')->string(50);
				$col->add();
				$col->drop();
			});
			self::fail('Expected SchemaException for double terminal action.');
		} catch (SchemaException $e) {
			self::assertStringContainsString('already has action', $e->getMessage());
		}

		// 3. Missing type on add()
		try {
			$items->alter(static function ($t): void {
				$t->column('no_type')->nullable()->add();
			});
			self::fail('Expected SchemaException for add() without type.');
		} catch (SchemaException $e) {
			self::assertStringContainsString('requires a type', $e->getMessage());
		}

		// 4. Incompatible action in create() (change/rename/drop/after/first)
		try {
			$schema->table('bad_create')->create(static function ($t): void {
				$t->column('x')->drop();
			});
			self::fail('Expected SchemaException for drop() inside create().');
		} catch (SchemaException $e) {
			self::assertStringContainsString('inside create()', $e->getMessage());
		}

		try {
			$schema->table('bad_pos')->create(static function ($t): void {
				$t->column('id')->int()->first()->add();
			});
			self::fail('Expected SchemaException for first() inside create().');
		} catch (SchemaException $e) {
			self::assertStringContainsString('only supported in alter()', $e->getMessage());
		}

		// 5. Duplicate column in create()
		try {
			$schema->table('dup_col')->create(static function ($t): void {
				$t->column('name')->string(50)->add();
				$t->column('name')->string(100)->add();
			});
			self::fail('Expected SchemaException for duplicate column in create().');
		} catch (SchemaException $e) {
			self::assertStringContainsString('Duplicate column', $e->getMessage());
		}

		// 6. Conflict between inline primary() and explicit primaryKey()
		try {
			$schema->table('pk_conflict')->create(static function ($t): void {
				$t->column('id')->int()->primary()->add();
				$t->primaryKey('id');
			});
			self::fail('Expected SchemaException for primary() vs primaryKey() conflict.');
		} catch (SchemaException $e) {
			self::assertStringContainsString('Cannot combine inline column->primary()', $e->getMessage());
		}

		// 7. drop() combined with type or modifiers
		try {
			$items->alter(static function ($t): void {
				$t->column('code')->string(50)->drop();
			});
			self::fail('Expected SchemaException for drop() with type.');
		} catch (SchemaException $e) {
			self::assertStringContainsString('cannot be combined', $e->getMessage());
		}

		// 8. Inline unique() on rename() or change() rejected early without partial DDL
		try {
			$items->alter(static function ($t): void {
				$t->column('code')->unique('unique_ref')->rename('ref');
			});
			self::fail('Expected SchemaException for inline unique() on rename().');
		} catch (SchemaException $e) {
			self::assertStringContainsString('not supported with rename()', $e->getMessage());
		}

		// 9. Modifiers on rename() without type rejected early without partial DDL
		try {
			$items->alter(static function ($t): void {
				$t->column('code')->first()->rename('ref');
			});
			self::fail('Expected SchemaException for untyped rename() with modifiers.');
		} catch (SchemaException $e) {
			self::assertStringContainsString('without a full column type', $e->getMessage());
		}

		// 10. unsigned() combined with raw() rejected explicitly
		try {
			$schema->table('bad_raw')->create(static function ($t): void {
				$t->column('n')->unsigned()->raw('INT')->add();
			});
			self::fail('Expected SchemaException for unsigned() with raw().');
		} catch (SchemaException $e) {
			self::assertStringContainsString('cannot combine unsigned() with raw()', $e->getMessage());
		}

		// 11. Duplicate column add() in alter() rejected before any DDL (no partial column created)
		try {
			$items->alter(static function ($t): void {
				$t->column('email')->string(120)->nullable()->add();
				$t->column('email')->string(150)->nullable()->add();
			});
			self::fail('Expected SchemaException for duplicate column add() in alter().');
		} catch (SchemaException $e) {
			self::assertStringContainsString('Duplicate column add', $e->getMessage());
		}

		// Verify original table remained untouched (zero partial DDL)
		self::assertTrue($items->hasColumn('code'));
		self::assertFalse($items->hasColumn('ref'));
		self::assertFalse($items->hasColumn('email'));
	}

	public function testOutOfDialectOptionsAndSqliteAutoIncrementGuard(): void
	{
		$db = Database::sqliteMemory();
		$schema = $db->schema();

		try {
			$schema->table('bad_opts')->create(static function ($t): void {
				$t->column('id')->int()->autoIncrement()->primary()->add();
				$t->engine('InnoDB');
			});
			self::fail('Expected UnsupportedDialectException for table engine on SQLite.');
		} catch (UnsupportedDialectException $e) {
			self::assertStringContainsString('table engine', $e->getMessage());
		}

		try {
			$schema->table('bad_autoinc')->create(static function ($t): void {
				$t->column('id')->int()->autoIncrement()->add();
				$t->column('code')->string(20)->add();
				$t->primaryKey(['id', 'code']);
			});
			self::fail('Expected UnsupportedDialectException for AUTO_INCREMENT outside single-column PK on SQLite.');
		} catch (UnsupportedDialectException $e) {
			self::assertStringContainsString('AUTO_INCREMENT', $e->getMessage());
		}

		$items = $schema->table('items');
		$items->create(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('name')->string(50)->add();
		});

		$this->expectException(UnsupportedDialectException::class);
		$this->expectExceptionMessage('column positioning');
		$items->alter(static function ($t): void {
			$t->column('code')->string(20)->nullable()->after('id')->add();
		});
	}

	public function testHasTableAndCommonAlterAvoidFullIntrospection(): void
	{
		$introspector = new class implements SchemaIntrospectorInterface {
			public int $tableExistsCalls = 0;

			public int $introspectCalls = 0;

			public function tableExists(ConnectionInterface $connection, string $qualifiedTable): bool
			{
				$this->tableExistsCalls++;

				return $qualifiedTable === 'app_users';
			}

			public function introspectTable(ConnectionInterface $connection, string $qualifiedTable): ?TableSchema
			{
				$this->introspectCalls++;

				return null;
			}
		};

		$db = Database::sqliteMemory(tablePrefix: 'app_');
		$db->sql('CREATE TABLE "app_users" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "name" TEXT NOT NULL)');
		$schema = new SchemaBuilder($db->connection(), $db->dialect(), null, $introspector);

		self::assertTrue($schema->hasTable('users'));
		self::assertFalse($schema->hasTable('missing'));

		// Common ALTER (addColumn) must NOT trigger full introspectTable()
		$schema->table('users')->alter(static function ($t): void {
			$t->column('email')->string(120)->nullable()->add();
		});

		self::assertSame(3, $introspector->tableExistsCalls);
		self::assertSame(0, $introspector->introspectCalls);
	}

	public function testMySqlDdlInsideActiveTransactionIsRefusedBeforeExecution(): void
	{
		$executedSql = [];
		$fakeMySqlInTx = new class ($executedSql) implements ConnectionInterface {
			/** @param list<string> $executedSql */
			public function __construct(public array &$executedSql)
			{
			}

			public function family(): DatabaseFamily
			{
				return DatabaseFamily::MySQL;
			}

			public function nativeDriver(): mixed
			{
				return null;
			}

			public function isInTransaction(): bool
			{
				return true;
			}

			public function tablePrefix(): string
			{
				return '';
			}

			public function fetchAll(string $sql, array $params = []): array
			{
				return [];
			}

			public function fetchOne(string $sql, array $params = []): ?array
			{
				return null;
			}

			public function iterate(string $sql, array $params = []): iterable
			{
				return [];
			}

			public function execute(string $sql, array $params = []): int
			{
				$this->executedSql[] = $sql;

				return 0;
			}

			public function lastInsertId(?string $sequence = null): string|false
			{
				return false;
			}

			public function transaction(callable $callback): mixed
			{
				return $callback();
			}
		};

		$schema = new SchemaBuilder($fakeMySqlInTx);

		try {
			$schema->table('tx_blocked')->create(static function ($t): void {
				$t->column('id')->int()->autoIncrement()->primary()->add();
				$t->engine('InnoDB');
			});
			self::fail('Expected SchemaException when running MySQL DDL inside an active transaction.');
		} catch (SchemaException $e) {
			self::assertStringContainsString('implicit commit', $e->getMessage());
		}

		self::assertSame([], $executedSql);
	}
}
