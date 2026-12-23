<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\Database;
use ON\Database\Query\Condition\ConditionTag;
use ON\Database\Query\Condition\ExistsCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\FunctionExpr;
use ON\Database\Query\Expression\WindowExpr;
use ON\Database\Query\Tag\TagSet;
use ON\Database\Schema\StorageType;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Adapted from overnight-data 251502cc (MIT). See MASTER-TESTS.md for the source cases. */
final class PhysicalQueryContractTest extends TestCase
{
	private Database $db;

	protected function setUp(): void
	{
		$this->db = Database::sqliteMemory('on_');
		$this->db->sql('CREATE TABLE on_posts (id INTEGER PRIMARY KEY, author INTEGER, amount INTEGER, title TEXT, published INTEGER DEFAULT 1)');
		$this->db->sql("INSERT INTO on_posts (id, author, amount, title) VALUES (1, 1, 8, 'Ada'), (2, 1, 8, NULL), (3, 1, 4, 'Bob'), (4, 2, 7, 'Cora')");
	}

	#[TestWith(['1.25'])]
	#[TestWith(['123456789012345.6789'])]
	#[TestWith(['12345678901234567890.1200'])]
	public function testCompiledSqliteDecimalColumnRoundTripsExactValues(string $amount): void
	{
		$type = $this->db->dialect()->compileStorageType(StorageType::decimal());
		$this->db->sql("CREATE TABLE on_payments (amount $type)");
		$payments = $this->db->table('payments');
		$payments->insert(['amount' => $amount])->execute();
		self::assertSame(['amount' => $amount], $payments->select('amount')->fetchOne());
	}

	public function testReadAndWriteUsePrefixOnQualifiedTable(): void
	{
		$posts = $this->db->table('main.posts');
		$posts->insert(['id' => 5, 'title' => 'note'])->execute();
		$posts->update(['title' => 'edited'])->where($posts->id->eq(5))->execute();
		$inner = $posts->select($posts->title->as('author.name'))->where($posts->id->eq(5));
		$outer = $inner->asSource('wrapped')->select('author.name')->orderBy('author.name');
		self::assertStringContainsString('"wrapped"."author.name"', $outer->toSql()->sql());
		self::assertSame([['author.name' => 'edited']], $outer->fetchAll());
		self::assertSame(1, $posts->delete()->where($posts->id->eq(5))->execute()->affectedRows);
		self::assertSame(0, $posts->delete()->where($posts->id->eq(5))->execute()->affectedRows);
		self::assertSame('main.on_posts', $this->db->table('main.on_posts')->qualifiedName());
	}

	public function testRawSqlParameterRemainsAValueAndFetchOnePreservesQuery(): void
	{
		$posts = $this->db->table('posts');
		$payload = "'; DROP TABLE on_posts; --";
		$expr = Expr::raw('title || ?', [$payload]);
		$query = $posts->select($expr->as('label'))->where($expr->eq('Ada' . $payload));
		$sql = $query->toSql();
		self::assertSame([$payload, $payload, 'Ada' . $payload], $sql->parameters());
		self::assertStringNotContainsString($payload, $sql->sql());
		self::assertSame(['label' => 'Ada' . $payload], $query->fetchOne());
		self::assertSame($sql->sql(), $query->toSql()->sql());
		self::assertSame(4, $posts->select()->count());
	}

	public function testAggregatesGroupingHavingSortingAndPaginationExecute(): void
	{
		$t = $this->db->table('posts');
		$total = new FunctionExpr('SUM', [$t->amount]);
		$query = $t->select($t->author, $total->as('total'),
			(new FunctionExpr('AVG', [$t->amount]))->as('mean'),
			(new FunctionExpr('MIN', [$t->amount]))->as('low'),
			(new FunctionExpr('MAX', [$t->amount]))->as('high'))
			->groupBy($t->author)->having($total->gt(6))->orderBy($total->desc())->limit(1);
		self::assertSame(2, $query->count());
		self::assertSame([['author' => 1, 'total' => 20, 'mean' => 20 / 3, 'low' => 4, 'high' => 8]], $query->fetchAll());
		self::assertSame(2, $query->offset(1)->fetchOne()['author'] ?? null);
		self::assertSame(['all_rows' => 4, 'authors' => 2], $t->select(
			(new FunctionExpr('COUNT', []))->as('all_rows'),
			(new FunctionExpr('COUNT_DISTINCT', [$t->author]))->as('authors'),
		)->fetchOne());
	}

	public function testNullConditionsPreserveExpressionParametersAndNestedFunctions(): void
	{
		$t = $this->db->table('posts');
		$name = new FunctionExpr('COALESCE', [$t->title, Expr::literal('fallback')]);
		$label = new FunctionExpr('CONCAT', [new FunctionExpr('UPPER', [$name]), Expr::literal('!')]);
		$q = $t->select($label->as('name'))->where($name->isNotNull(), $t->id->eq(2));
		self::assertSame(['fallback', '!', 'fallback', 2], $q->toSql()->parameters());
		self::assertSame(['name' => 'FALLBACK!'], $q->fetchOne());
		self::assertFalse($t->select()->where($name->isNull())->exists());
		self::assertSame(1, $t->select()->where($t->title->like('A%'))->count());
		self::assertSame(2, $t->select()->where($t->title->notLike('A%'))->count());
	}

	public function testRanksWithCompositePartitionAndTies(): void
	{
		$t = $this->db->table('posts');
		$t->insert(['id' => 5, 'author' => 1, 'amount' => 1, 'published' => 0])->execute();
		$partition = [$t->author, $t->published];
		$order = [$t->amount->desc()];
		$rank = new WindowExpr('RANK', $partition, $order);
		$dense = new WindowExpr('DENSE_RANK', $partition, $order);
		$q = $t->select($t->id, $rank->as('r'), $dense->as('d'))->asSource('ranked')->orderBy('id');
		self::assertSame([1, 1, 3, 1, 1], array_column($q->fetchAll(), 'r'));
		self::assertSame([1, 1, 2, 1, 1], array_column($q->fetchAll(), 'd'));
	}

	public function testCorrelatedSubqueryAndLogicalOperators(): void
	{
		$p = $this->db->table('posts', 'p');
		$q = $this->db->table('posts', 'q');
		$higher = $q->select('id')->where($q->author->eq($p->author), $q->amount->gt($p->amount));
		$top = $p->select('id')->where(Expr::not(Expr::or(new ExistsCondition($higher), $p->id->in([1, 4]))));
		self::assertSame([['id' => 2]], $top->fetchAll());
	}

	public function testSkippedInsertCannotRecoverAStaleIdAndNullIsReturned(): void
	{
		$t = $this->db->table('posts');
		$first = $t->insert(['author' => 3])->returning('id', 'title')->execute();
		self::assertSame(['id' => 5, 'title' => null], $first->firstRow());
		foreach ([true, false] as $returning) {
			$insert = $t->insert(['id' => 5])->ignoreConflictOn(['id']);
			$result = ($returning ? $insert->returning('id') : $insert)->execute();
			self::assertSame(0, $result->affectedRows);
			self::assertNull($result->generatedId);
			self::assertNull($result->firstRow());
		}
	}

	public function testTagSetAndConditionListPreserveMetadataAndPrefixBoundaries(): void
	{
		$tags = TagSet::of([' scope.app.tenant ', ConditionTag::USER, 'scope.app.tenant']);
		self::assertSame(['scope.app.tenant', 'user'], $tags->all());
		self::assertTrue($tags->hasAllTags('scope.*', '*.tenant', ConditionTag::USER));
		self::assertFalse($tags->hasPrefix('scope.ap'));
		self::assertTrue($tags->hasAnyPrefix('scope.app', 'other'));

		$t = $this->db->table('posts');
		$q = $t->select();
		$q->conditions()->add($t->id->gt(1), $tags, ['owner' => 7]);
		$q->where($t->amount->gt(4), 'price');
		$copy = $q->copy();
		$copy->conditions()->replaceByTag('price', $t->amount->eq(7));
		self::assertSame(['owner' => 7], $copy->conditions()->getItems()[0]->getMeta());
		$copy->conditions()->removeByAllTags('user', 'scope.*');
		self::assertSame([7], $copy->toSql()->parameters());
		self::assertSame([1, 4], $q->toSql()->parameters());
	}
}
