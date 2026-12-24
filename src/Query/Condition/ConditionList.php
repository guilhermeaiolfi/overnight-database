<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

use ArrayIterator;
use BackedEnum;
use Countable;
use IteratorAggregate;
use ON\Database\Query\Tag\TagSet;
use Traversable;

/**
 * Ordered list of tagged conditions supporting removal and replacement by tag or prefix.
 *
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 *
 * @implements IteratorAggregate<int, ConditionItem>
 */
final class ConditionList implements IteratorAggregate, Countable
{
	/**
	 * @var list<ConditionItem>
	 */
	private array $entries = [];

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param array<string, mixed> $meta
	 */
	public function add(
		ConditionInterface $condition,
		BackedEnum|string|array|TagSet $tags = ConditionTag::USER,
		array $meta = [],
	): void {
		$this->entries[] = new ConditionItem($condition, $tags, $meta);
	}

	public function addItem(ConditionItem $item): void
	{
		$this->entries[] = $item;
	}

	/**
	 * @param list<ConditionInterface> $conditions
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param array<string, mixed> $meta
	 */
	public function addAll(
		array $conditions,
		BackedEnum|string|array|TagSet $tags = ConditionTag::USER,
		array $meta = [],
	): void {
		$tagSet = TagSet::of($tags);

		foreach ($conditions as $condition) {
			$this->entries[] = new ConditionItem($condition, $tagSet, $meta);
		}
	}

	public function replaceByTag(BackedEnum|string $tag, ConditionInterface ...$conditions): void
	{
		$normalized = TagSet::normalizeTag($tag);
		$this->removeByTag($normalized);

		foreach ($conditions as $condition) {
			$this->entries[] = new ConditionItem($condition, $normalized);
		}
	}

	public function replaceByPrefix(BackedEnum|string $prefix, ConditionInterface ...$conditions): void
	{
		$normalized = TagSet::normalizeTag($prefix);
		$this->removeByPrefix($normalized);

		foreach ($conditions as $condition) {
			$this->entries[] = new ConditionItem($condition, $normalized);
		}
	}

	public function removeByTag(BackedEnum|string ...$patterns): void
	{
		if ($patterns === []) {
			return;
		}

		$this->entries = array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => ! $entry->hasAnyTag(...$patterns),
		));
	}

	public function removeByAllTags(BackedEnum|string ...$patterns): void
	{
		if ($patterns === []) {
			return;
		}

		$this->entries = array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => ! $entry->hasAllTags(...$patterns),
		));
	}

	public function removeByPrefix(BackedEnum|string ...$prefixes): void
	{
		if ($prefixes === []) {
			return;
		}

		$this->entries = array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => ! $entry->getTagSet()->hasAnyPrefix(...$prefixes),
		));
	}

	/**
	 * @param callable(ConditionItem): bool $predicate
	 */
	public function removeWhere(callable $predicate): void
	{
		$this->entries = array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => ! $predicate($entry),
		));
	}

	public function hasTag(BackedEnum|string $pattern): bool
	{
		foreach ($this->entries as $entry) {
			if ($entry->hasTag($pattern)) {
				return true;
			}
		}

		return false;
	}

	public function hasPrefix(BackedEnum|string $prefix): bool
	{
		foreach ($this->entries as $entry) {
			if ($entry->hasTagPrefix($prefix)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<ConditionInterface>
	 */
	public function getAll(): array
	{
		return array_map(
			static fn (ConditionItem $entry): ConditionInterface => $entry->getCondition(),
			$this->entries,
		);
	}

	/**
	 * @return list<ConditionItem>
	 */
	public function getItems(): array
	{
		return $this->entries;
	}

	/**
	 * @return list<ConditionInterface>
	 */
	public function getByTag(BackedEnum|string $pattern): array
	{
		$matched = [];

		foreach ($this->entries as $entry) {
			if ($entry->hasTag($pattern)) {
				$matched[] = $entry->getCondition();
			}
		}

		return $matched;
	}

	/**
	 * @return list<ConditionInterface>
	 */
	public function getByPrefix(BackedEnum|string $prefix): array
	{
		$matched = [];

		foreach ($this->entries as $entry) {
			if ($entry->hasTagPrefix($prefix)) {
				$matched[] = $entry->getCondition();
			}
		}

		return $matched;
	}

	public function clear(): void
	{
		$this->entries = [];
	}

	public function isEmpty(): bool
	{
		return $this->entries === [];
	}

	/**
	 * Checks whether these AND-combined physical conditions satisfy the write guard.
	 *
	 * @param iterable<ConditionInterface> $conditions
	 */
	public static function hasEffectiveFilter(iterable $conditions): bool
	{
		foreach ($conditions as $condition) {
			if (self::isEffectiveCondition($condition)) {
				return true;
			}
		}

		return false;
	}

	public function count(): int
	{
		return count($this->entries);
	}

	public function cloneList(): self
	{
		$copy = new self();
		$copy->entries = $this->entries;

		return $copy;
	}

	/**
	 * @return Traversable<int, ConditionItem>
	 */
	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->entries);
	}

	private static function isEffectiveCondition(ConditionInterface $condition, bool $negated = false): bool
	{
		if ($condition instanceof InCondition) {
			return $condition->values === [] ? ($condition->negated === $negated) : true;
		}

		if ($condition instanceof NotCondition) {
			return self::isEffectiveCondition($condition->condition, ! $negated);
		}

		if ($condition instanceof LogicalCondition) {
			$isAnd = ($condition->operator === LogicalOperator::AND) !== $negated;
			if ($isAnd) {
				foreach ($condition->conditions as $child) {
					if (self::isEffectiveCondition($child, $negated)) {
						return true;
					}
				}

				return false;
			}

			foreach ($condition->conditions as $child) {
				if (! self::isEffectiveCondition($child, $negated)) {
					return false;
				}
			}

			return true;
		}

		return true;
	}
}
