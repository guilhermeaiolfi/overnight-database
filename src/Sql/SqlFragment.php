<?php

declare(strict_types=1);

namespace ON\Database\Sql;

/**
 * Immutable SQL fragment with positional parameters.
 *
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 */
final readonly class SqlFragment
{
	/**
	 * @param list<mixed> $parameters
	 */
	public function __construct(
		private string $sql,
		private array $parameters = [],
	) {
	}

	/**
	 * @param list<mixed> $parameters
	 */
	public static function withParameters(string $sql, array $parameters): self
	{
		return new self($sql, $parameters);
	}

	public static function raw(string $sql): self
	{
		return new self($sql);
	}

	public function sql(): string
	{
		return $this->sql;
	}

	/**
	 * @return list<mixed>
	 */
	public function parameters(): array
	{
		return $this->parameters;
	}
}
