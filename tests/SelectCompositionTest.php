<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use InvalidArgumentException;
use LogicException;
use ON\Database\Database;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ExistsCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\ExprRewriter;
use ON\Database\Query\Expression\FunctionExpr;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\SubqueryExpr;
use ON\Database\Query\Expression\TupleExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\Expression\WindowExpr;
use ON\Database\Query\SelectBuilder;
use ON\Database\Sql\Dialect\PostgresDialect;
use ON\Database\Sql\Dialect\SqlServerDialect;
use ON\Database\Sql\SqlExpressionCompiler;
use PHPUnit\Framework\TestCase;

final class SelectCompositionTest extends TestCase
{
	use NestedSelectContract;

	public function testNestedSelect(): void
	{
		$this->checkNestedSelect(Database::sqliteMemory('x_'));
	}

	public function testRewriterRespectsScopeAndPreservesTaggedFilters(): void
	{
		$t = Database::sqliteMemory('x_')->table('scores', 's');
		$source = $t->select($t->id)->where($t->id->gt(5));
		$page = $source->asSource('page');
		$page->conditions()->add(Expr::column('id')->eq(7), ['visible', 'scope:owner'], ['key' => 1]);
		$rewrite = new ExprRewriter(static fn (ValueExpressionInterface $v) =>
			$v instanceof LiteralExpr ? Expr::literal(9) : $v);
		$copy = $page->copy($rewrite);
		$item = $copy->conditions()->getItems()[0];
		self::assertTrue($item->hasAllTags('visible', 'scope:owner'));
		self::assertSame(['key' => 1], $item->getMeta());
		self::assertSame([5, 9], $copy->toSql()->parameters());

		$nestedOnly = new ExprRewriter(subquery: static fn (SelectBuilder $q) => $q->copy($rewrite));
		self::assertSame([9, 7], $page->copy($nestedOnly)->toSql()->parameters());
		self::assertSame([5], $copy->withoutTag('visible')->toSql()->parameters());
		self::assertSame([5, 7], $page->toSql()->parameters());
	}

	public function testCopyIsolatesEveryNestedPositionEvenWithACustomVisitor(): void
	{
		$db = Database::sqliteMemory();
		$t = $db->table('items', 'i');
		$sub = $db->table('others')->select('id')->where(Expr::column('id')->gt(5));
		$scalar = new SubqueryExpr($sub);
		$query = $t->select($scalar->as('ref.id'))
			->join('links', $t->id->eq($scalar))
			->where(new ExistsCondition($sub), $t->id->in($sub))
			->groupBy($scalar)->having($scalar->gt(1))->orderBy($scalar);
		$copy = $query->copy(new ExprRewriter(static fn (ValueExpressionInterface $v) => $v));
		$sub->where(Expr::column('id')->lt(10));
		self::assertSame([5, 5, 5, 5, 5, 5, 1, 5], $copy->toSql()->parameters());
		self::assertStringContainsString('AS "ref.id"', $copy->toSql()->sql());
		self::assertNotSame($copy->toSql()->parameters(), $query->toSql()->parameters());
	}

	public function testCyclicQueryFailsAndCanBeRepaired(): void
	{
		$t = Database::sqliteMemory()->table('items');
		$a = $t->select('id');
		$b = $t->select('id')->where($t->id->in($a));
		$a->where(new ExistsCondition($b), 'cycle');
		foreach (['copy', 'toSql'] as $method) {
			try {
				$a->$method();
				self::fail('Expected cycle detection.');
			} catch (LogicException $e) {
				self::assertStringContainsString('Cyclic', $e->getMessage());
			}
		}
		$a->withoutTag('cycle');
		self::assertSame([], $b->copy()->toSql()->parameters());
	}

	public function testFunctionsAndWindowArgumentsRetainPositionalBindings(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE events (id INTEGER)');
		$db->sql('INSERT INTO events VALUES (1)');
		$t = $db->table('events');
		$year = new FunctionExpr('YEAR', [Expr::literal('2026-12-23')]);
		$order = new FunctionExpr('ADD', [$t->id, Expr::literal(3)]);
		$rank = new WindowExpr('DENSE_RANK', [Expr::literal(2)], [$order->asc()]);
		$query = $t->select($year->as('yr'), $rank->as('pos'));
		self::assertSame(['2026-12-23', 2, 3], $query->toSql()->parameters());
		self::assertSame(['yr' => 2026, 'pos' => 1], $query->fetchOne());
		self::assertSame('CAST(EXTRACT(YEAR FROM ?) AS INTEGER)', (new SqlExpressionCompiler(new PostgresDialect()))->compileExpression($year)->sql());
		self::assertSame('DATEPART(YEAR, ?)', (new SqlExpressionCompiler(new SqlServerDialect()))->compileExpression($year)->sql());
	}

	public function testInvalidFunctionAndWindowNamesAreRejected(): void
	{
		foreach ([
			static fn () => new FunctionExpr('unknown', []),
			static fn () => new FunctionExpr('COUNT', [Expr::literal(1), Expr::literal(2)]),
			static fn () => new WindowExpr('unknown'),
			static fn () => new TupleExpr([]),
			static fn () => Database::sqliteMemory()->table('items')->select()->asSource(' '),
		] as $build) {
			try {
				$build();
				self::fail('Expected invalid expression.');
			} catch (InvalidArgumentException $error) {
				self::assertNotSame('', $error->getMessage());
			}
		}
	}

	public function testSqlServerRejectsUnsupportedShapes(): void
	{
		$compiler = new SqlExpressionCompiler(new SqlServerDialect());
		foreach ([new WindowExpr('ROW_NUMBER'), new TupleExpr([Expr::column('a'), Expr::column('b')])] as $expression) {
			try {
				$compiler->compileExpression($expression);
				self::fail('Expected an unsupported operation.');
			} catch (UnsupportedOperationException $error) {
				self::assertStringContainsString('SQL Server', $error->getMessage());
			}
		}
	}
}
