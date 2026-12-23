<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

use BackedEnum;
use ON\Database\Query\Tag\TagSet;

/**
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 */
final readonly class ConditionItem
{
	private TagSet $tagSet;

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param array<string, mixed> $meta
	 */
	public function __construct(
		private ConditionInterface $condition,
		BackedEnum|string|array|TagSet $tags = ConditionTag::USER,
		private array $meta = [],
	) {
		$this->tagSet = TagSet::of($tags);
	}

	public function getCondition(): ConditionInterface
	{
		return $this->condition;
	}

	public function getTagSet(): TagSet
	{
		return $this->tagSet;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getMeta(): array
	{
		return $this->meta;
	}

	public function hasTag(BackedEnum|string $pattern): bool
	{
		return $this->tagSet->hasTag($pattern);
	}

	public function hasAnyTag(BackedEnum|string ...$patterns): bool
	{
		return $this->tagSet->hasAnyTag(...$patterns);
	}

	public function hasAllTags(BackedEnum|string ...$patterns): bool
	{
		return $this->tagSet->hasAllTags(...$patterns);
	}

	public function hasTagPrefix(BackedEnum|string $prefix): bool
	{
		return $this->tagSet->hasPrefix($prefix);
	}
}
