<?php

declare(strict_types=1);

namespace ON\Database\Query\Write;

enum WriteOperation: string
{
	case INSERT = 'insert';
	case UPDATE = 'update';
	case DELETE = 'delete';
}
