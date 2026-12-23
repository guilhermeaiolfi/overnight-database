<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

enum LogicalOperator: string
{
	case AND = 'AND';
	case OR = 'OR';
}
