<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\Database;
use ON\Database\Query\Condition\ExistsCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\FunctionExpr;
use ON\Database\Query\Expression\SubqueryExpr;
use ON\Database\Query\Expression\TupleExpr;
use ON\Database\Query\Expression\WindowExpr;

trait NestedSelectContract
{
	private function checkNestedSelect(Database $db): void
	{
		$db->schema()->table('scores')->create(static function ($table): void {
			$table->column('id')->int()->primary()->add();
			$table->column('owner_id')->int()->add();
			$table->column('points')->int()->add();
		});
		foreach ([[1, 1, 10], [2, 1, 20], [3, 2, 7], [4, 2, 9], [5, 2, 9]] as [$id, $owner, $points]) {
			$db->table('scores')->insert(['id' => $id, 'owner_id' => $owner, 'points' => $points])->execute();
		}

		$s = $db->table('scores', 's');
		$rank = new WindowExpr('ROW_NUMBER', [$s->owner_id], [$s->points->desc(), $s->id->asc()]);
		$source = $s->select($s->id, $rank->as('position'))->where($s->points->gt(7));
		$id = Expr::column('id', 'page');
		$page = $source->asSource('page')
			->select((new FunctionExpr('ADD', [$id, Expr::literal(100)]))->as('adjusted'))
			->where(Expr::column('position')->eq(1))
			->orderBy($id);
		$source->where($s->id->lt(0));

		$sql = $page->copy()->toSql();
		self::assertSame([100, 7, 1], $sql->parameters());
		self::assertSame(1, substr_count($sql->sql(), $s->qualifiedName()));
		self::assertStringNotContainsString($db->connection()->tablePrefix() . 'page', $sql->sql());
		self::assertSame([102, 104], array_map('intval', array_column($page->fetchAll(), 'adjusted')));
		self::assertSame(2, $page->count());
		self::assertTrue($page->exists());

		$other = $db->table('scores', 'other');
		$peers = $other->select($other->id)->where($other->owner_id->eq($s->owner_id));
		$maximum = $peers->copy()->select(new FunctionExpr('MAX', [$other->points]));
		$better = $peers->copy()->where($other->points->gt($s->points));
		$pairs = $other->select($other->owner_id, $other->id)->where($other->points->gte(9));
		$leaders = $s->select($s->id, (new SubqueryExpr($maximum))->as('best'))
			->where(new ExistsCondition($better, negated: true))
			->where((new TupleExpr([$s->owner_id, $s->id]))->in($pairs))
			->where($s->id->notIn($other->select($other->id)->where($other->id->eq(5))))
			->orderBy($s->id);
		$copy = $leaders->copy();
		$pairs->where($other->id->lt(0));
		self::assertSame([9, 5], $copy->toSql()->parameters());
		self::assertSame([['id' => 2, 'best' => 20], ['id' => 4, 'best' => 9]], $copy->fetchAll());
		self::assertSame([], $leaders->fetchAll());
	}
}
