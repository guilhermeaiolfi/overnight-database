<?php

declare(strict_types=1);

namespace ON\Database\Query\Condition;

enum ComparisonOperator: string
{
	case EQ = '=';
	case NEQ = '!=';
	case GT = '>';
	case GTE = '>=';
	case LT = '<';
	case LTE = '<=';
	case LIKE = 'LIKE';
	case NOT_LIKE = 'NOT LIKE';
}
