<?php

declare(strict_types=1);

namespace ON\Database\Query;

use BackedEnum;
use InvalidArgumentException;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\ConditionTag;
use ON\Database\Query\Tag\TagSet;

/**
 * Shared fluent WHERE + tag management for SelectBuilder, UpdateBuilder, and DeleteBuilder.
 */
trait TaggedWhereTrait
{
	private readonly ConditionList $conditions;

	/**
	 * Accepts one or more ConditionInterface instances, with an optional trailing tag argument
	 * (positional or named `tags:`).
	 *
	 * Examples:
	 *   ->where($t->id->eq(10))
	 *   ->where($t->id->eq(10), 'scope:tenant')
	 *   ->where($t->id->eq(10), tags: ['scope:tenant', 'user'])
	 *   ->where($t->resource_id->eq('a'), $t->action_id->eq('read'))
	 *   ->where($t->resource_id->eq('a'), $t->action_id->eq('read'), 'scope:acl')
	 *
	 * @param ConditionInterface|BackedEnum|string|list<BackedEnum|string>|TagSet ...$rest
	 */
	public function where(
		ConditionInterface $first,
		ConditionInterface|BackedEnum|string|array|TagSet ...$rest,
	): static {
		$conditions = [$first];
		$tags = ConditionTag::USER;

		if (array_key_exists('tags', $rest)) {
			$rawTags = $rest['tags'];
			if ($rawTags instanceof ConditionInterface) {
				throw new InvalidArgumentException('Named argument "tags" must be a tag, tag list, or TagSet.');
			}
			$tags = $rawTags;
			unset($rest['tags']);
		}

		$positional = array_values($rest);
		$count = count($positional);

		foreach ($positional as $index => $arg) {
			if ($arg instanceof ConditionInterface) {
				$conditions[] = $arg;
				continue;
			}

			if ($index === $count - 1) {
				$tags = $arg;
				continue;
			}

			throw new InvalidArgumentException('Optional tag argument must be the last argument to where().');
		}

		$this->conditions->addAll($conditions, $tags);

		return $this;
	}

	public function conditions(): ConditionList
	{
		return $this->conditions;
	}

	public function withoutTag(BackedEnum|string ...$tags): static
	{
		$this->conditions->removeByTag(...$tags);

		return $this;
	}

	public function withoutTagPrefix(BackedEnum|string ...$prefixes): static
	{
		$this->conditions->removeByPrefix(...$prefixes);

		return $this;
	}
}
