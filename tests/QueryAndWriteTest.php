<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use InvalidArgumentException;
use ON\Database\Database;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expr;
use ON\Database\Query\Tag\TagSet;
use ON\Database\Query\Write\PersistenceCommand;
use PHPUnit\Framework\TestCase;

final class QueryAndWriteTest extends TestCase
{
	private Database $db;

	protected function setUp(): void
	{
		$this->db = Database::sqliteMemory(tablePrefix: 'app_');
		$schema = $this->db->schema();
		$schema->table('users')->create(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('name')->string(100)->default('')->add();
			$t->column('email')->string(120)->unique()->add();
			$t->column('role')->string(40)->default('member')->add();
			$t->column('active')->bool()->default(true)->add();
			$t->column('tenant_id')->int()->default(1)->add();
		});
		$schema->table('posts')->create(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('user_id')->int()->add();
			$t->column('name')->string(150)->default('')->add();
			$t->column('title')->string(150)->add();
		});
		$schema->table('employees')->create(static function ($t): void {
			$t->column('id')->int()->autoIncrement()->primary()->add();
			$t->column('name')->string(100)->add();
			$t->column('manager_id')->int()->nullable()->add();
		});
	}

	public function testSelectFieldExpressionsDynamicFieldTagsAndAggregates(): void
	{
		$users = $this->db->table('users');

		$r1 = $users->insert(['email' => 'a@example.com', 'role' => 'admin', 'active' => true, 'tenant_id' => 1])->returning('id')->execute();
		$r2 = $users->insert(['email' => 'b@example.com', 'role' => 'member', 'active' => false, 'tenant_id' => 1])->returning('id')->execute();
		$r3 = $users->insert(['email' => 'c@example.com', 'role' => 'member', 'active' => true, 'tenant_id' => 2])->returning('id')->execute();

		self::assertSame(1, $r1->affectedRows);
		self::assertSame(1, $r1->generatedId);
		self::assertSame(2, $r2->generatedId);
		self::assertSame(3, $r3->generatedId);

		// Magic property ($users->id) + dynamic field($name) + trailing tag
		$dynamicCol = 'role';
		$query = $users->select($users->id, $users->email, $users->field($dynamicCol))
			->where($users->active->eq(true))
			->where($users->tenant_id->eq(1), 'scope:tenant')
			->orderBy($users->id->desc());

		$rows = $query->fetchAll();
		self::assertCount(1, $rows);
		self::assertSame('a@example.com', $rows[0]['email']);
		self::assertSame('admin', $rows[0]['role']);

		// Removing tag expands results
		$query->withoutTag('scope:tenant');
		$expanded = $query->fetchAll();
		self::assertCount(2, $expanded);
		self::assertSame('c@example.com', $expanded[0]['email']);

		// count() ignores pagination (limit/offset/orderBy)
		$paginated = $users->select()
			->where($users->active->eq(true))
			->orderBy($users->id->asc())
			->limit(1)
			->offset(1);
		self::assertCount(1, $paginated->fetchAll());
		self::assertSame(2, $paginated->count());
		self::assertTrue($paginated->exists());

		// limit(0) preserved in exists() and fetchOne()
		self::assertFalse($users->select()->limit(0)->exists());
		self::assertNull($users->select()->limit(0)->fetchOne());

		// distinct() + offset() in exists() preserves projection so distinct rows are not collapsed to constant 1
		self::assertTrue($users->select()->distinct()->offset(1)->exists());
		self::assertTrue($users->select()->distinct()->offset(2)->exists());
		self::assertFalse($users->select()->distinct()->offset(3)->exists());
	}

	public function testJoinWithTableAliases(): void
	{
		$users = $this->db->table('users');
		$posts = $this->db->table('posts');

		$u = $users->insert(['name' => 'Ana', 'email' => 'author@example.com', 'role' => 'author', 'active' => true, 'tenant_id' => 1])->returning('id')->execute();
		$posts->insert(['user_id' => $u->generatedId, 'name' => 'Post A', 'title' => 'First Post'])->execute();

		$uAlias = $this->db->table('users', 'u');
		$pAlias = $this->db->table('posts', 'p');

		// String join with alias still works
		$rows = $pAlias->select($pAlias->title, $uAlias->email->as('author_email'))
			->join('users', $pAlias->user_id->eq($uAlias->id), 'u')
			->where($uAlias->active->eq(true))
			->fetchAll();

		self::assertSame([
			['title' => 'First Post', 'author_email' => 'author@example.com'],
		], $rows);

		// Table object join WITHOUT explicit aliases, with prefix and homonymous columns ('id', 'name')
		$noAliasRows = $posts->select('id', 'name', $users->name->as('author'))
			->join($users, $posts->user_id->eq($users->id))
			->orderBy('author', 'id')
			->fetchAll();

		self::assertSame([
			['id' => 1, 'name' => 'Post A', 'author' => 'Ana'],
		], $noAliasRows);

		// exists() with projection-alias orderBy (with and without offset)
		$orderedWithAlias = $posts->select('name', $users->name->as('author'))
			->join($users, $posts->user_id->eq($users->id))
			->orderBy('author');
		self::assertTrue($orderedWithAlias->exists());
		self::assertTrue($orderedWithAlias->offset(0)->exists());
		self::assertFalse($orderedWithAlias->offset(5)->exists());

		// count() on select(), select('*'), and simple homonymous columns (select('id', $users->id)) + join() projects 1
		$joinQuery = $posts->select()->join($users, $posts->user_id->eq($users->id));
		self::assertSame(1, $joinQuery->count());
		self::assertSame(1, $posts->select('*')->join($users, $posts->user_id->eq($users->id))->count());
		self::assertSame(1, $posts->select('id', $users->id)->join($users, $posts->user_id->eq($users->id))->count());

		// distinct() + join() + count() with explicit aliased projection
		self::assertSame(
			1,
			$posts->select($posts->id, $users->id->as('author_id'))
				->distinct()
				->join($users, $posts->user_id->eq($users->id))
				->count(),
		);

		// exists() with join + orderBy('id') + offset() without subquery duplicate column issue
		self::assertTrue($posts->select()->join($users, $posts->user_id->eq($users->id))->orderBy('id')->offset(0)->exists());
		self::assertFalse($posts->select()->join($users, $posts->user_id->eq($users->id))->orderBy('id')->offset(1)->exists());

		// exists() preserving projection alias needed by groupBy('owner')
		self::assertTrue($posts->select($posts->user_id->as('owner'))->groupBy('owner')->exists());

		// External alias on Table object in join() is rejected early
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('$table->as(\'a\')');
		$posts->select()->join($users, $posts->user_id->eq($users->id), 'a');
	}

	public function testSelfLeftJoinWithTableObjectsAndAliases(): void
	{
		$employees = $this->db->table('employees');
		$boss = $employees->insert(['name' => 'Carla', 'manager_id' => null])->returning('id')->execute();
		$employees->insert(['name' => 'Bruno', 'manager_id' => $boss->generatedId])->execute();

		$e = $this->db->table('employees', 'e');
		$m = $this->db->table('employees', 'm');

		$rows = $e->select('id', 'name', $m->name->as('manager_name'))
			->leftJoin($m, $e->manager_id->eq($m->id))
			->orderBy('id')
			->fetchAll();

		self::assertSame([
			['id' => 1, 'name' => 'Carla', 'manager_name' => null],
			['id' => 2, 'name' => 'Bruno', 'manager_name' => 'Carla'],
		], $rows);
	}

	public function testAliasedTableIsRejectedForWrites(): void
	{
		$aliased = $this->db->table('users', 'u');

		try {
			$aliased->insert(['email' => 'x@example.com']);
			self::fail('Expected UnsupportedOperationException for aliased insert.');
		} catch (UnsupportedOperationException) {
			// expected
		}

		try {
			$aliased->update(['role' => 'guest']);
			self::fail('Expected UnsupportedOperationException for aliased update.');
		} catch (UnsupportedOperationException) {
			// expected
		}

		$this->expectException(UnsupportedOperationException::class);
		$aliased->delete();
	}

	public function testUpdateAndDeleteRequireEffectiveFilterOrExplicitAll(): void
	{
		$users = $this->db->table('users');
		$users->insert(['email' => 'one@example.com'])->execute();
		$users->insert(['email' => 'two@example.com'])->execute();

		// 1. UPDATE without filter -> UnsafeWriteException
		try {
			$users->update(['role' => 'banned'])->execute();
			self::fail('Expected UnsafeWriteException for unfiltered UPDATE.');
		} catch (UnsafeWriteException) {
			// expected
		}

		// 2. DELETE without filter -> UnsafeWriteException
		try {
			$users->delete()->execute();
			self::fail('Expected UnsafeWriteException for unfiltered DELETE.');
		} catch (UnsafeWriteException) {
			// expected
		}

		// 3. Removing all tagged filters before execute -> UnsafeWriteException
		try {
			$users->delete()
				->where($users->email->eq('one@example.com'), 'scope:temp')
				->withoutTag('scope:temp')
				->execute();
			self::fail('Expected UnsafeWriteException after removing all tagged filters.');
		} catch (UnsafeWriteException) {
			// expected
		}

		// 4. Empty notIn([]) tautology alone -> UnsafeWriteException
		try {
			$users->delete()->where($users->id->notIn([]))->execute();
			self::fail('Expected UnsafeWriteException for vacuous notIn([]).');
		} catch (UnsafeWriteException) {
			// expected
		}

		// 5. OR with vacuous notIn([]) -> UnsafeWriteException
		try {
			$users->update(['role' => 'x'])
				->where(Expr::or($users->id->eq(1), $users->id->notIn([])))
				->execute();
			self::fail('Expected UnsafeWriteException for OR containing vacuous notIn([]).');
		} catch (UnsafeWriteException) {
			// expected
		}

		// 6. NOT(in([])) tautology -> UnsafeWriteException
		try {
			$users->delete()->where(Expr::not($users->id->in([])))->execute();
			self::fail('Expected UnsafeWriteException for NOT(in([])).');
		} catch (UnsafeWriteException) {
			// expected
		}

		// 6b. NOT(in([]) AND tenant = 7) via De Morgan -> UnsafeWriteException
		try {
			$users->delete()->where(Expr::not(Expr::and($users->id->in([]), $users->tenant_id->eq(7))))->execute();
			self::fail('Expected UnsafeWriteException for NOT(in([]) AND ...).');
		} catch (UnsafeWriteException) {
			// expected
		}

		// 6c. NOT(NOT(notIn([]))) double negation tautology -> UnsafeWriteException
		try {
			$users->delete()->where(Expr::not(Expr::not($users->id->notIn([]))))->execute();
			self::fail('Expected UnsafeWriteException for NOT(NOT(notIn([]))).');
		} catch (UnsafeWriteException) {
			// expected
		}

		// 6d. in([]) (empty set = 0 rows) remains a valid effective filter (affects 0 rows)
		$emptyInRes = $users->delete()->where($users->id->in([]))->execute();
		self::assertSame(0, $emptyInRes->affectedRows);
		self::assertSame(2, $users->select()->count());

		// 7. Explicit all() succeeds
		$updated = $users->update(['role' => 'archived'])->all()->execute();
		self::assertSame(2, $updated->affectedRows);

		$deleted = $users->delete()->all()->execute();
		self::assertSame(2, $deleted->affectedRows);
		self::assertSame(0, $users->select()->count());
	}

	public function testReturningAndIgnoreConflictOnSqliteViaSingleWriteExecutor(): void
	{
		$users = $this->db->table('users');

		$ins = $users->insert(['email' => 'unique@example.com', 'role' => 'editor'])
			->returning('id', 'email', 'role')
			->execute();

		self::assertSame(1, $ins->affectedRows);
		self::assertSame('unique@example.com', $ins->firstRow()['email'] ?? null);

		// Repeat insert with ignoreConflictOn skips duplicate without error
		$dup = $users->insert(['email' => 'unique@example.com', 'role' => 'other'])
			->ignoreConflictOn(['email'])
			->execute();

		self::assertSame(0, $dup->affectedRows);

		// Direct PersistenceCommand execution uses the exact same executor
		$direct = $this->db->execute(PersistenceCommand::insert('users', ['email' => 'direct@example.com'], returning: ['id', 'email']));
		self::assertSame(1, $direct->affectedRows);
		self::assertSame('direct@example.com', $direct->firstRow()['email'] ?? null);
	}

	public function testNullComparisonSemanticsAndColumnOperand(): void
	{
		$employees = $this->db->table('employees');
		$employees->insert(['name' => 'CEO', 'manager_id' => null])->execute();
		$employees->insert(['name' => 'Dev', 'manager_id' => 1])->execute();

		// eq(null) -> IS NULL; neq(null) -> IS NOT NULL
		$nullSql = $employees->select('name')->where($employees->manager_id->eq(null))->toSql();
		self::assertStringContainsString('IS NULL', $nullSql->sql());
		self::assertSame([], $nullSql->parameters());
		self::assertSame([['name' => 'CEO']], $employees->select('name')->where($employees->manager_id->eq(null))->fetchAll());

		$notNullSql = $employees->select('name')->where($employees->manager_id->neq(null))->toSql();
		self::assertStringContainsString('IS NOT NULL', $notNullSql->sql());
		self::assertSame([], $notNullSql->parameters());
		self::assertSame([['name' => 'Dev']], $employees->select('name')->where($employees->manager_id->neq(null))->fetchAll());

		// Comparing against another ColumnExpr continues to work
		$selfMatch = $employees->select('name')->where($employees->id->eq($employees->manager_id))->fetchAll();
		self::assertSame([], $selfMatch);
	}

	public function testSelectBuilderCopyIsolatesConditionsAndPagination(): void
	{
		$users = $this->db->table('users');
		$users->insert(['email' => 'a@example.com', 'tenant_id' => 1])->execute();
		$users->insert(['email' => 'b@example.com', 'tenant_id' => 2])->execute();

		$base = $users->select('email')->where($users->tenant_id->eq(1));
		$snapshot = $base->copy();

		$base->where($users->email->eq('nonexistent@example.com'))->limit(0);

		self::assertSame([['email' => 'a@example.com']], $snapshot->fetchAll());
		self::assertSame([], $base->fetchAll());
	}

	public function testTagSetWildcardRemovalPrefixAndInvalidTagRejection(): void
	{
		$users = $this->db->table('users');
		$list = new ConditionList();
		$list->add($users->tenant_id->eq(1), ['scope.tenant', 'policy:org'], ['source' => 'ctx']);
		$list->add($users->active->eq(true), 'scope.soft_delete', ['source' => 'soft']);
		$list->add($users->role->eq('admin'), 'user', ['source' => 'user']);

		// Wildcard query and both '.' and ':' prefixes
		self::assertTrue($list->hasTag('scope.*'));
		self::assertTrue($list->hasPrefix('scope'));
		self::assertTrue($list->hasPrefix('policy'));
		self::assertCount(2, $list->getByTag('scope.*'));
		self::assertCount(2, $list->getByPrefix('scope'));
		self::assertCount(1, $list->getByPrefix('policy'));

		// Remove by wildcard preserves remaining items and their tags/metadata
		$list->removeByTag('scope.*');
		$remaining = $list->getItems();
		self::assertCount(1, $remaining);
		self::assertTrue($remaining[0]->hasTag('user'));
		self::assertSame(['source' => 'user'], $remaining[0]->getMeta());

		// Empty tag set and stored wildcard tag are rejected
		try {
			TagSet::of([]);
			self::fail('Expected InvalidArgumentException for empty TagSet.');
		} catch (InvalidArgumentException) {
			// expected
		}

		$this->expectException(InvalidArgumentException::class);
		TagSet::of('scope.*');
	}
}
