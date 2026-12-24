<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EffectiveWriteFilterTest extends TestCase
{
	/** @param list<ConditionInterface> $conditions */
	#[DataProvider('filters')]
	public function testEvaluatesAndCombinedPhysicalPredicates(array $conditions, bool $effective): void
	{
		self::assertSame($effective, ConditionList::hasEffectiveFilter($conditions));
	}

	/** @return iterable<string, array{list<ConditionInterface>, bool}> */
	public static function filters(): iterable
	{
		$id = Expr::column('id');
		$match = $id->eq(1);
		$emptyIn = $id->in([]);
		$emptyNotIn = $id->notIn([]);

		yield 'no filter' => [[], false];
		yield 'empty IN matches no rows' => [[$emptyIn], true];
		yield 'empty NOT IN matches every row' => [[$emptyNotIn], false];
		yield 'negated empty IN' => [[Expr::not($emptyIn)], false];
		yield 'negated empty NOT IN' => [[Expr::not($emptyNotIn)], true];
		yield 'double negation' => [[Expr::not(Expr::not($emptyNotIn))], false];
		yield 'AND with a tautology' => [[Expr::and($emptyNotIn, $match)], true];
		yield 'OR with a tautology' => [[Expr::or($emptyNotIn, $match)], false];
		yield 'AND across list entries' => [[$emptyNotIn, $match], true];
		yield 'NOT turns AND into OR' => [[Expr::not(Expr::and($emptyIn, $match))], false];
		yield 'NOT turns OR into AND' => [[Expr::not(Expr::or($emptyIn, $match))], true];
		yield 'nonempty NOT IN' => [[$id->notIn([1])], true];
	}

	public function testAcceptsLazyPhysicalPredicates(): void
	{
		$id = Expr::column('id');
		$conditions = static function () use ($id): iterable {
			yield $id->notIn([]);
			yield $id->eq(1);
		};

		self::assertTrue(ConditionList::hasEffectiveFilter($conditions()));
	}
}
