<?php

declare(strict_types=1);

namespace ON\Database\Query\Expression;

final class RawExpr extends AbstractValueExpression
{
	/**
	 * @param list<mixed> $parameters
	 */
	public function __construct(
		public readonly string $sql,
		public readonly array $parameters = [],
	) {
	}
}
