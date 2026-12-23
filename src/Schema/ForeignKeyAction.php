<?php

declare(strict_types=1);

namespace ON\Database\Schema;

enum ForeignKeyAction: string
{
	case NO_ACTION = 'NO ACTION';
	case RESTRICT = 'RESTRICT';
	case CASCADE = 'CASCADE';
	case SET_NULL = 'SET NULL';
	case SET_DEFAULT = 'SET DEFAULT';
}
