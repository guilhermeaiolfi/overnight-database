<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use Closure;
use ON\Database\ConnectionConfig;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\SchemaException;
use ON\Database\Exception\TransactionException;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expr;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Schema\Builder\TableBlueprint;
use ON\Database\Schema\ForeignKeyAction;
use ON\Database\Sql\Dialect\Capability;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Optional real MySQL/MariaDB integration test.
 * Skipped unless ON_DATABASE_TEST_MYSQL_DSN is explicitly configured.
 */
final class MySqlIntegrationTest extends TestCase
{
	use NestedSelectContract;

	private ?Database $db = null;
	private ConnectionConfig $config;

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

		$this->config = new ConnectionConfig(
			dsn: $dsn,
			username: is_string($user) ? $user : null,
			password: is_string($pass) ? $pass : null,
			tablePrefix: $prefix,
		);
		$this->db = Database::connect($this->config);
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

	public function testExplicitIdWithDifferentCasingIsNeverTreatedAsGenerated(): void
	{
		self::assertNotNull($this->db);
		$this->tablesToCleanup[] = 'notes';
		$name = $this->config->tablePrefix . 'notes';
		$this->db->sql("CREATE TABLE $name (ID INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(50)) ENGINE=InnoDB");
		$this->db->insert(PersistenceCommand::insert('notes', ['title' => 'first']));
		$command = PersistenceCommand::insert('notes', ['id' => 99, 'title' => 'second'], ['ID', 'title']);
		$result = $this->db->insert($command);
		self::assertSame(['ID' => 99, 'title' => 'second'], $result->firstRow());
		self::assertNull($result->generatedId);
	}

	public function testInsertDiscoversAnAlternateCompositeKeyForADefaultPrimaryKey(): void
	{
		self::assertNotNull($this->db);
		$this->tablesToCleanup[] = 'alternate_notes';
		$name = $this->config->tablePrefix . 'alternate_notes';
		$this->db->sql("CREATE TABLE $name (note_key VARCHAR(12) PRIMARY KEY DEFAULT '0042', Tenant INT, Slug VARCHAR(20), UNIQUE(Tenant, Slug)) ENGINE=InnoDB");
		$command = PersistenceCommand::insert('alternate_notes', ['tenant' => 1, 'slug' => 'first'], ['note_key']);
		self::assertSame(['note_key' => '0042'], $this->db->insert($command)->firstRow());
	}

	public function testMatchingAcceptsMixedCaseTableAndDottedIndexName(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		$this->tablesToCleanup[] = 'Links';
		$name = $this->config->tablePrefix . 'Links';
		$db->sql("CREATE TABLE $name (id INT AUTO_INCREMENT PRIMARY KEY, code INT NOT NULL, UNIQUE KEY `v1.code` (code)) ENGINE=InnoDB");
		$command = PersistenceCommand::insert('Links', ['code' => 1], ['id']);
		self::assertSame(['id' => 1], $db->insertOrMatch($command, ['code'])->firstRow());
		self::assertSame(1, $db->insertOrMatch($command, ['code'])->matchedRows);
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testMatchingInsertRespectsSnapshotIsolation(bool $snapshot): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		if ($snapshot) {
			if (! self::hasInnoDbSnapshotIsolation($db)) {
				self::markTestSkipped('Requires MariaDB with innodb_snapshot_isolation.');
			}
			$db->sql('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
			$db->sql('SET SESSION innodb_snapshot_isolation = ON');
		} else {
			self::allowCurrentLockingReadsAfterSnapshot($db);
		}
		$this->tablesToCleanup[] = 'links';
		$name = $this->config->tablePrefix . 'links';
		$db->sql("CREATE TABLE $name (id INT AUTO_INCREMENT PRIMARY KEY, owner_id INT, target_id INT, note VARCHAR(20), UNIQUE(owner_id, target_id)) ENGINE=InnoDB");
		$second = Database::connect($this->config);
		$match = ['owner_id', 'target_id'];
		$command = PersistenceCommand::insert('links', ['owner_id' => 1, 'target_id' => 2, 'note' => 'proposal'], ['id']);
		try {
			$db->transaction(static function () use ($db, $second, $command, $match, $name): void {
				self::assertSame([], $db->table('links')->select('id')->fetchAll());
				$second->sql("INSERT INTO $name VALUES (42, 1, 2, 'winner')");
				$result = $db->insertOrMatch($command, $match);
				self::assertSame(1, $result->matchedRows);
				self::assertSame(['id' => 42], $result->firstRow());
			});
				self::assertFalse($snapshot);
		} catch (QueryExecutionException|TransactionException $error) {
			if (! $snapshot) {
				throw $error;
			}
			$failure = $error instanceof TransactionException ? $error->getPrevious() : $error;
			self::assertInstanceOf(QueryExecutionException::class, $failure);
			$driver = $failure->getPrevious();
			self::assertInstanceOf(PDOException::class, $driver);
			self::assertSame(1020, $driver->errorInfo[1] ?? null);
		}
		self::assertSame([['note' => 'winner']], $db->table('links')->select('note')->fetchAll());
	}

	public function testOrdinaryReturningUsesDiscoveredKeysAndPreservesScopes(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		$this->tablesToCleanup[] = 'images';
		$name = $this->config->tablePrefix . 'images';
		$db->sql("CREATE TABLE $name (image_id INT AUTO_INCREMENT PRIMARY KEY, news_id INT, status INT, path VARCHAR(20)) ENGINE=InnoDB");
		$db->sql("CREATE TRIGGER {$name}_stamp BEFORE INSERT ON $name FOR EACH ROW SET NEW.status = 7");
		$table = $db->table('images');
		$insert = $table->insert(['news_id' => 10, 'path' => 'a'])->returning('status')->execute();
		self::assertSame([['status' => 7]], $insert->rows);
		self::assertNull($insert->generatedId);
		$db->sql("INSERT INTO $name (news_id, path) VALUES (10, 'b'), (11, 'c')");
		$update = $db->execute($table->where('news_id', 10)->update(['status' => 7])->returning('status')->toCommand());
		self::assertSame(2, $update->matchedRows);
		self::assertSame([['status' => 7], ['status' => 7]], $update->rows);
		$delete = $table->where('news_id', 10)->delete()->returning('status', 'path')->execute();
		self::assertSame(2, $delete->matchedRows);
		self::assertEqualsCanonicalizing([['status' => 7, 'path' => 'a'], ['status' => 7, 'path' => 'b']], $delete->rows);
		self::assertSame([['path' => 'c']], $table->select('path')->fetchAll());
	}

	public function testOversizeCompositeGuardStagesOneDeleteAndPreservesOuterRollback(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		if ($db->family() !== DatabaseFamily::MySQL) {
			self::markTestSkipped('MySQL temporary key staging.');
		}
		$this->tablesToCleanup[] = 'large_set';
		$name = $this->config->tablePrefix . 'large_set';
		$db->sql("CREATE TABLE $name (a INT, b VARCHAR(8), PRIMARY KEY(a,b)) ENGINE=InnoDB");
		$db->sql("INSERT INTO $name VALUES (0,'001')");
		for ($step = 1; $step < 32768; $step *= 2) {
			$db->sql("INSERT INTO $name SELECT a + $step, b FROM $name");
		}
		$rollback = new RuntimeException('rollback staged delete');
		try {
			$db->transaction(static function () use ($db, $rollback): void {
				$before = self::sessionCounter($db, 'Com_delete');
				$write = $db->table('large_set')->where('b', '001')->delete()->returning('a')->execute();
				self::assertSame(32768, $write->affectedRows);
				self::assertCount(32768, $write->rows);
				self::assertSame($before + 1, self::sessionCounter($db, 'Com_delete'));
				throw $rollback;
			});
		} catch (RuntimeException $error) {
			self::assertSame($rollback, $error);
		}
		self::assertSame(32768, $db->table('large_set')->select()->count());
	}

	public function testNestedSelect(): void
	{
		self::assertNotNull($this->db);
		$this->tablesToCleanup[] = 'scores';
		$this->checkNestedSelect($this->db);
	}

	public function testLockingReadSeesCurrentValueAndLocksUntilCommit(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		$this->tablesToCleanup[] = 'locks';
		$db->schema()->table('locks')->create(static function (TableBlueprint $table): void {
			$table->column('id')->int()->primary()->add();
			$table->column('score')->int()->add();
			$table->engine('InnoDB');
		});
		$table = $db->table('locks');
		$table->insert(['id' => 1, 'score' => 7])->execute();
		$query = $table->select('score')->where($table->field('id')->eq(1));
		try {
			$query->fetchAllForUpdate();
			self::fail('Expected the read to require a transaction.');
		} catch (UnsupportedOperationException $failure) {
			self::assertStringContainsString('active transaction', $failure->getMessage());
		}

		$other = Database::connect($this->config);
		$other->sql('SET SESSION innodb_lock_wait_timeout = 1');
		$otherTable = $other->table('locks');
		self::allowCurrentLockingReadsAfterSnapshot($db);
		$db->transaction(static function () use ($query, $otherTable): void {
			self::assertSame([['score' => 7]], $query->fetchAll());
			$otherTable->update(['score' => 8])->where($otherTable->field('id')->eq(1))->execute();
			self::assertSame([['score' => 8]], $query->fetchAllForUpdate());

			try {
				$otherTable->update(['score' => 9])->where($otherTable->field('id')->eq(1))->execute();
				self::fail('Expected the other connection to wait for the row lock.');
			} catch (QueryExecutionException $failure) {
				$driverFailure = $failure->getPrevious();
				self::assertInstanceOf(PDOException::class, $driverFailure);
				self::assertSame(1205, $driverFailure->errorInfo[1] ?? null);
			}
		});
		$otherTable->update(['score' => 9])->where($otherTable->field('id')->eq(1))->execute();
		self::assertSame([['score' => 9]], $query->fetchAll());
	}

	public function testMyIsamAcceptsLockingReadAndKeyedUpdateWithoutTransactionalGuarantees(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		$this->tablesToCleanup[] = 'nontransactional';
		$db->schema()->table('nontransactional')->create(static function (TableBlueprint $table): void {
			$table->column('id')->int()->primary()->add();
			$table->column('score')->int()->add();
			$table->engine('MyISAM');
		});
		$table = $db->table('nontransactional');
		$table->insert(['id' => 1, 'score' => 7])->execute();
		$other = Database::connect($this->config)->table('nontransactional');
		$rollback = new RuntimeException('Rollback MyISAM transaction');

		try {
			$db->transaction(static function () use ($db, $table, $other, $rollback): void {
				self::assertSame([['id' => 1]], $table->select('id')->fetchAllForUpdate());
				$other->update(['score' => 8])->where($other->field('id')->eq(1))->execute();
				$guard = new ConditionList();
				$guard->add($table->field('score')->eq(8));
				$result = $db->executeUpdateByKey(
					PersistenceCommand::update('nontransactional', ['score' => 9], $guard, returning: ['score']),
					['id' => 1],
				);
				self::assertSame(1, $result->matchedRows);
				self::assertSame(1, $result->affectedRows);
				self::assertSame([['score' => 9]], $result->rows);
				throw $rollback;
			});
		} catch (RuntimeException $e) {
			self::assertSame($rollback, $e);
		}
		self::assertSame([['score' => 9]], $table->select('score')->fetchAll());
	}

	public function testUpdateReadbackLocksExactTuplesAndCountsUnchangedRows(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		$this->tablesToCleanup[] = 'pairs';
		$name = $this->config->tablePrefix . 'pairs';
		$db->sql("CREATE TABLE $name (a INT, b INT, score INT, tenant INT, PRIMARY KEY(a, b)) ENGINE=InnoDB");
		$db->sql("INSERT INTO $name VALUES (1, 1, 9, 7), (2, 2, 0, 7), (1, 2, 0, 8), (2, 1, 0, 8)");
		$db->sql("CREATE TRIGGER {$name}_normalize BEFORE UPDATE ON $name FOR EACH ROW
			SET NEW.score = IF(NEW.score = 8, 9, NEW.score)");
		$table = $db->table('pairs');
		$command = $table->update(['score' => 8])->where($table->tenant->eq(7))
			->returning('a', 'score')->toCommand()->readBackBy('a', 'b');

		$selects = self::sessionCounter($db, 'Com_select');
		$updates = self::sessionCounter($db, 'Com_update');
		$result = $db->execute($command);
		self::assertSame($selects + 2, self::sessionCounter($db, 'Com_select'));
		self::assertSame($updates + 1, self::sessionCounter($db, 'Com_update'));
		self::assertSame(2, $result->matchedRows);
		self::assertSame(1, $result->affectedRows);
		self::assertEqualsCanonicalizing([['a' => 1, 'score' => 9], ['a' => 2, 'score' => 9]], $result->rows);
		self::assertSame(0, $db->execute($command)->affectedRows);
		$found = Database::connect(new ConnectionConfig(
			$this->config->dsn, $this->config->username, $this->config->password,
			[PDO::MYSQL_ATTR_FOUND_ROWS => true], $this->config->tablePrefix,
		));
		$unchanged = $found->execute($command);
		self::assertSame(2, $unchanged->affectedRows);
		self::assertSame(2, $unchanged->matchedRows);
		self::assertCount(2, $unchanged->rows);
		self::assertSame([['score' => 0], ['score' => 0]], $table->select('score')->where($table->tenant->eq(8))->fetchAll());
	}

	public function testUpdateReadbackDoesNotAdmitANewMatchAfterTheLockingRead(): void
	{
		self::assertNotNull($this->db);
		$other = $this->db;
		$this->tablesToCleanup[] = 'candidates';
		$name = $this->config->tablePrefix . 'candidates';
		$other->sql("CREATE TABLE $name (id INT PRIMARY KEY, score INT) ENGINE=InnoDB");
		$other->sql("INSERT INTO $name VALUES (1, 9), (2, 0)");
		$other->sql('SET SESSION innodb_lock_wait_timeout = 2');

		$pdo = new PDO($this->config->dsn, $this->config->username, $this->config->password);
		$db = Database::fromPdo($pdo, $this->config->tablePrefix);
		$db->sql('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
		$insert = static fn () => $other->sql("INSERT INTO $name VALUES (3, 0)");
		$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BeforeWriteStatement::class, [$insert]]);

		$table = $db->table('candidates');
		$update = $table->update(['score' => 9])->where($table->id->gt(0))->returning('id')->toCommand();
		$result = $db->execute($update->readBackBy('id'));
		self::assertSame(2, $result->matchedRows);
		self::assertSame(1, $result->affectedRows);
		self::assertEqualsCanonicalizing([1, 2], array_column($result->rows, 'id'));
		self::assertSame([9, 9, 0], array_column($other->fetchAll("SELECT score FROM $name ORDER BY id"), 'score'));
	}

	public function testLockedDeleteExcludesNewMatchesUnderReadCommitted(): void
	{
		self::assertNotNull($this->db);
		$other = $this->db;
		if ($other->dialect()->supports(Capability::DeleteReturning)) {
			self::markTestSkipped('Requires the locking DELETE fallback.');
		}
		$this->tablesToCleanup[] = 'images';
		$name = $this->config->tablePrefix . 'images';
		$other->sql("CREATE TABLE $name (id INT PRIMARY KEY, news_id INT) ENGINE=InnoDB");
		$other->sql("INSERT INTO $name VALUES (1, 10), (2, 11)");
		$other->sql('SET SESSION innodb_lock_wait_timeout = 2');
		$pdo = new PDO($this->config->dsn, $this->config->username, $this->config->password);
		$db = Database::fromPdo($pdo, $this->config->tablePrefix);
		$db->sql('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
		$insert = static fn () => $other->sql("INSERT INTO $name VALUES (3, 10)");
		$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BeforeWriteStatement::class, [$insert]]);
		$write = $db->table('images')->where('news_id', 10)->delete()->returning('id')->execute();
		self::assertSame([['id' => 1]], $write->rows);
		self::assertSame([2, 3], array_column($other->fetchAll("SELECT id FROM $name ORDER BY id"), 'id'));
	}

	public function testUpdateReadbackRollsBackMovedKeyInsideCallerTransaction(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		$this->tablesToCleanup[] = 'moving';
		$name = $this->config->tablePrefix . 'moving';
		$db->sql("CREATE TABLE $name (id INT PRIMARY KEY, score INT) ENGINE=InnoDB");
		$db->sql("INSERT INTO $name VALUES (1, 0), (2, 0)");
		$db->sql("CREATE TRIGGER {$name}_move BEFORE UPDATE ON $name FOR EACH ROW SET NEW.id = OLD.id + 10");
		$db->transaction(static function () use ($db, $name): void {
			$db->sql("INSERT INTO $name VALUES (3, 0)");
			try {
				$db->execute(PersistenceCommand::update('moving', ['score' => 1], all: true, returning: ['id'])->readBackBy('id'));
				self::fail('Expected a readback failure.');
			} catch (UnsafeWriteException) {
				self::assertSame([1, 2, 3], array_column($db->fetchAll("SELECT id FROM $name ORDER BY id"), 'id'));
			}
		});
	}

	public function testKeyedUpdateDistinguishesNoOpFromNoMatchAndBypassesOldSnapshot(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		$this->tablesToCleanup[] = 'guarded';
		$db->schema()->table('guarded')->create(static function (TableBlueprint $table): void {
			$table->column('id')->int()->primary()->add();
			$table->column('score')->int()->add();
			$table->engine('InnoDB');
		});
		$table = $db->table('guarded');
		$table->insert(['id' => 1, 'score' => 7])->execute();
		$other = Database::connect($this->config)->table('guarded');
		$db->sql('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		self::allowCurrentLockingReadsAfterSnapshot($db);
		$db->transaction(static function () use ($db, $table, $other): void {
			self::assertSame([['score' => 7]], $table->select('score')->fetchAll());
			$other->update(['score' => 8])->where($other->field('id')->eq(1))->execute();

			$guard = new ConditionList();
			$guard->add($table->field('score')->eq(8), 'scope:score');
			$command = PersistenceCommand::update('guarded', ['score' => 8], $guard, returning: ['score']);
			$noOp = $db->executeUpdateByKey($command, ['id' => 1]);
			self::assertSame(1, $noOp->matchedRows);
			self::assertSame(0, $noOp->affectedRows);
			self::assertSame([['score' => 8]], $noOp->rows);

			$update = PersistenceCommand::update('guarded', ['score' => 9], $guard, returning: ['*']);
			$after = new ConditionList();
			$after->add($table->field('score')->eq(9));
			$changed = $db->executeUpdateByKey($update, ['id' => 1], $after);
			self::assertSame(1, $changed->matchedRows);
			self::assertSame(1, $changed->affectedRows);
			self::assertSame([['id' => 1, 'score' => 9]], $changed->rows);
			$miss = $db->executeUpdateByKey($command, ['id' => 1]);
			self::assertSame(0, $miss->matchedRows);
			self::assertSame(0, $miss->affectedRows);
			self::assertSame([], $miss->rows);
		});
	}

	public function testKeyedUpdateCountsStatementsWithExplicitFoundRows(): void
	{
		self::assertNotNull($this->db);
		$default = $this->db;
		$this->tablesToCleanup[] = 'found_rows';
		$default->schema()->table('found_rows')->create(static function (TableBlueprint $table): void {
			$table->column('id')->int()->primary()->add();
			$table->column('score')->int()->add();
			$table->engine('InnoDB');
		});
		$default->table('found_rows')->insert(['id' => 1, 'score' => 8])->execute();
		$options = [PDO::MYSQL_ATTR_FOUND_ROWS => true];
		$optedIn = Database::connect(new ConnectionConfig(
			$this->config->dsn,
			$this->config->username,
			$this->config->password,
			$options,
			$this->config->tablePrefix,
		));
		$external = Database::fromPdo(
			new PDO($this->config->dsn, $this->config->username, $this->config->password, $options),
			$this->config->tablePrefix,
		);
		$persistentOptions = [PDO::ATTR_PERSISTENT => $this->config->tablePrefix];
		$pooled = Database::fromPdo(new PDO($this->config->dsn, $this->config->username, $this->config->password, $persistentOptions));
		$persistent = Database::connect(new ConnectionConfig(
			$this->config->dsn,
			$this->config->username,
			$this->config->password,
			$persistentOptions + $options,
			$this->config->tablePrefix,
		));
		self::assertSame($pooled->fetchOne('SELECT CONNECTION_ID() AS id'), $persistent->fetchOne('SELECT CONNECTION_ID() AS id'));

		$command = PersistenceCommand::update('found_rows', ['score' => 8], returning: ['score']);
		foreach ([[$default, 2, 0], [$optedIn, 1, 1], [$external, 2, 1], [$persistent, 2, 0]] as [$db, $selects, $affected]) {
			$beforeSelect = self::sessionCounter($db, 'Com_select');
			$beforeWrite = self::sessionCounter($db, 'Com_update');
			$result = $db->transaction(static fn () => $db->executeUpdateByKey($command, ['id' => 1]));
			self::assertSame($selects, self::sessionCounter($db, 'Com_select') - $beforeSelect);
			self::assertSame(1, self::sessionCounter($db, 'Com_update') - $beforeWrite);
			self::assertSame(1, $result->matchedRows);
			self::assertSame($affected, $result->affectedRows);
			self::assertSame([['score' => 8]], $result->rows);
		}

		$guard = new ConditionList();
		$guard->add(Expr::rawCondition('EXISTS (SELECT 1 FROM (SELECT ? AS allowed) AS permission WHERE allowed = 1)', [1]));
		$guarded = PersistenceCommand::update('found_rows', ['score' => 9], $guard, returning: ['score']);
		$optedIn->transaction(static function () use ($optedIn, $guarded): void {
			$result = $optedIn->executeUpdateByKey($guarded, ['id' => 1]);
			self::assertSame(1, $result->matchedRows);
			self::assertSame([['score' => 9]], $result->rows);
			$before = self::sessionCounter($optedIn, 'Com_select');
			$missing = $optedIn->executeUpdateByKey($guarded, ['id' => 2]);
			self::assertSame($before, self::sessionCounter($optedIn, 'Com_select'));
			self::assertSame(0, $missing->matchedRows);
			self::assertSame(0, $missing->affectedRows);
			self::assertSame([], $missing->rows);
		});
	}

	public function testMariaDbSnapshotConflictPropagatesFromKeyedUpdate(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		if (! self::hasInnoDbSnapshotIsolation($db)) {
			self::markTestSkipped('Requires MariaDB with innodb_snapshot_isolation.');
		}
		$db->sql('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		$db->sql('SET SESSION innodb_snapshot_isolation = ON');
		$this->tablesToCleanup[] = 'snapshot_conflict';
		$db->schema()->table('snapshot_conflict')->create(static function (TableBlueprint $table): void {
			$table->column('id')->int()->primary()->add();
			$table->column('score')->int()->add();
			$table->engine('InnoDB');
		});
		$table = $db->table('snapshot_conflict');
		$table->insert(['id' => 1, 'score' => 7])->execute();
		$other = Database::connect($this->config)->table('snapshot_conflict');
		try {
			$db->transaction(static function () use ($db, $table, $other): void {
				self::assertSame([['score' => 7]], $table->select('score')->fetchAll());
				$other->update(['score' => 8])->where($other->field('id')->eq(1))->execute();
				$db->executeUpdateByKey(PersistenceCommand::update('snapshot_conflict', ['score' => 9]), ['id' => 1]);
			});
			self::fail('Expected MariaDB to report a snapshot conflict.');
		} catch (QueryExecutionException|TransactionException $e) {
			$queryFailure = $e instanceof TransactionException ? $e->getPrevious() : $e;
			self::assertInstanceOf(QueryExecutionException::class, $queryFailure);
			$driverFailure = $queryFailure->getPrevious();
			self::assertInstanceOf(PDOException::class, $driverFailure);
			self::assertSame(1020, $driverFailure->errorInfo[1] ?? null);
		}
		self::assertSame([['score' => 8]], $table->select('score')->fetchAll());
	}

	private static function allowCurrentLockingReadsAfterSnapshot(Database $db): void
	{
		if (self::hasInnoDbSnapshotIsolation($db)) {
			// These test cases require a locking read to advance past the established snapshot.
			$db->sql('SET SESSION innodb_snapshot_isolation = OFF');
		}
	}

	private static function hasInnoDbSnapshotIsolation(Database $db): bool
	{
		return $db->family() === DatabaseFamily::MariaDB
			&& $db->fetchOne("SHOW SESSION VARIABLES WHERE Variable_name = 'innodb_snapshot_isolation'") !== null;
	}

	private static function sessionCounter(Database $db, string $name): int
	{
		$row = $db->fetchOne('SHOW SESSION STATUS WHERE Variable_name = ?', [$name]);
		$value = $row['Value'] ?? null;
		self::assertIsNumeric($value);

		return (int) $value;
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
			$insert = PersistenceCommand::insertDefaults('notes', ['id']);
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

	public function testIndividualInsertAndGuardedDeleteFallback(): void
	{
		self::assertNotNull($this->db);
		$db = $this->db;
		if ($db->dialect()->supports(Capability::InsertReturning) || $db->dialect()->supports(Capability::DeleteReturning)) {
			self::markTestSkipped('Requires a server without native INSERT and DELETE RETURNING.');
		}
		$this->tablesToCleanup[] = 'individual_notes';
		$table = $db->table('individual_notes');
		$quotedTable = $db->dialect()->quoteIdentifier($table->qualifiedName());
		$trigger = $db->dialect()->quoteIdentifier($table->qualifiedName() . '_stamp');
		$db->sql("CREATE TABLE {$quotedTable} (note_key BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, title VARCHAR(30), stamp INT DEFAULT 0) ENGINE=InnoDB");
		$db->sql("CREATE TRIGGER {$trigger} BEFORE INSERT ON {$quotedTable} FOR EACH ROW SET NEW.stamp = 17");
		$insert = PersistenceCommand::insert('individual_notes', ['title' => 'draft'], ['note_key', 'stamp']);
		$result = $db->insert($insert);
		self::assertSame(1, $result->generatedId);
		self::assertSame([['note_key' => 1, 'stamp' => 17]], $result->rows);

		$guard = new ConditionList();
		$guard->add($table->field('title')->eq('published'));
		$delete = PersistenceCommand::delete('individual_notes', $guard, returning: ['title']);
		$missing = $db->executeDeleteByKey($delete, ['note_key' => 1]);
		self::assertSame(0, $missing->affectedRows);
		self::assertSame([], $missing->rows);

		$delete = PersistenceCommand::delete('individual_notes', returning: ['title', 'stamp']);
		$deleted = $db->executeDeleteByKey($delete, ['note_key' => 1]);
		self::assertSame(1, $deleted->matchedRows);
		self::assertSame([['title' => 'draft', 'stamp' => 17]], $deleted->rows);
		self::assertSame([], $table->select()->fetchAll());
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
		$u = $db->table('users')->insert(['name' => 'Ana'])->returning('id')->execute();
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

/** Interleave a second connection only after the locking read has completed. */
final class BeforeWriteStatement extends PDOStatement
{
	protected function __construct(private readonly Closure $beforeWrite)
	{
	}

	/** @param array<array-key, mixed>|null $params */
	public function execute(?array $params = null): bool
	{
		if (str_starts_with($this->queryString, 'UPDATE ') || str_starts_with($this->queryString, 'DELETE ')) {
			($this->beforeWrite)();
		}

		return parent::execute($params);
	}
}
