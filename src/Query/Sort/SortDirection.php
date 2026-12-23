<?php

declare(strict_types=1);

namespace ON\Database\Query\Sort;

enum SortDirection: string
{
	case ASC = 'ASC';
	case DESC = 'DESC';
}
