<?php

declare(strict_types=1);

namespace ON\Database\Sql\Dialect;

/** Native SQL features available on the configured connection. */
enum Capability
{
	case SelectForUpdate;
	case InsertReturning;
	case UpdateReturning;
	case DeleteReturning;
	case OnConflictDoNothing;
}
