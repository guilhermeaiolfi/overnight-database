<?php

declare(strict_types=1);

namespace ON\Database\Query\Tag;

use BackedEnum;
use InvalidArgumentException;

/**
 * Immutable set of normalized string tags supporting exact and prefix matching.
 *
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 */
final readonly class TagSet
{
	/**
	 * @param list<string> $tags
	 */
	private function __construct(
		private array $tags,
	) {
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|self $tags
	 */
	public static function of(BackedEnum|string|array|self $tags): self
	{
		if ($tags instanceof self) {
			return $tags;
		}

		$list = is_array($tags) ? $tags : [$tags];
		$normalized = [];
		$seen = [];

		foreach ($list as $tag) {
			$name = self::normalizeTag($tag);
			if (! isset($seen[$name])) {
				$seen[$name] = true;
				$normalized[] = $name;
			}
		}

		if ($normalized === []) {
			throw new InvalidArgumentException('A TagSet requires at least one tag.');
		}

		return new self($normalized);
	}

	public static function normalizeTag(BackedEnum|string $tag): string
	{
		$value = $tag instanceof BackedEnum ? (string) $tag->value : $tag;
		$trimmed = trim($value);
		if ($trimmed === '') {
			throw new InvalidArgumentException('Tag name cannot be empty.');
		}
		if (str_contains($trimmed, '*')) {
			throw new InvalidArgumentException(sprintf('Stored tag "%s" cannot contain wildcard "*".', $trimmed));
		}

		return $trimmed;
	}

	public static function normalizePattern(BackedEnum|string $pattern): string
	{
		$value = $pattern instanceof BackedEnum ? (string) $pattern->value : $pattern;
		$trimmed = trim($value);
		if ($trimmed === '') {
			throw new InvalidArgumentException('Tag pattern cannot be empty.');
		}

		return $trimmed;
	}

	public static function matchesPattern(string $tag, string $pattern): bool
	{
		if (! str_contains($pattern, '*')) {
			return $tag === $pattern;
		}

		$parts = explode('*', $pattern);
		$escaped = array_map(
			static fn (string $part): string => preg_quote($part, '/'),
			$parts,
		);
		$regex = '/^' . implode('.*', $escaped) . '$/sD';

		return preg_match($regex, $tag) === 1;
	}

	/**
	 * @return list<string>
	 */
	public function all(): array
	{
		return $this->tags;
	}

	public function hasTag(BackedEnum|string $pattern): bool
	{
		$needle = self::normalizePattern($pattern);

		foreach ($this->tags as $tag) {
			if (self::matchesPattern($tag, $needle)) {
				return true;
			}
		}

		return false;
	}

	public function hasAnyTag(BackedEnum|string ...$patterns): bool
	{
		foreach ($patterns as $pattern) {
			if ($this->hasTag($pattern)) {
				return true;
			}
		}

		return false;
	}

	public function hasAllTags(BackedEnum|string ...$patterns): bool
	{
		if ($patterns === []) {
			return false;
		}

		foreach ($patterns as $pattern) {
			if (! $this->hasTag($pattern)) {
				return false;
			}
		}

		return true;
	}

	public function hasPrefix(BackedEnum|string $prefix): bool
	{
		$needle = self::normalizeTag($prefix);

		foreach ($this->tags as $tag) {
			if ($tag === $needle || str_starts_with($tag, $needle . ':') || str_starts_with($tag, $needle . '.')) {
				return true;
			}
		}

		return false;
	}

	public function hasAnyPrefix(BackedEnum|string ...$prefixes): bool
	{
		foreach ($prefixes as $prefix) {
			if ($this->hasPrefix($prefix)) {
				return true;
			}
		}

		return false;
	}
}
