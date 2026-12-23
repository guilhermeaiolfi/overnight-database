<?php

declare(strict_types=1);

namespace ON\Database\Query\Expression;

use ON\Database\Query\SelectBuilder;

final class SubqueryExpr extends AbstractValueExpression
{
	public function __construct(public readonly SelectBuilder $query)
	{
	}
}
