<?php

declare(strict_types=1);

namespace ON\Database\Schema;

/**
 * Portable storage type categories for schema definitions.
 *
 * Adapted from guilhermeaiolfi/overnight-data (MIT License).
 */
enum StorageTypeKind: string
{
	case INT = 'int';
	case BIGINT = 'bigint';
	case FLOAT = 'float';
	case DECIMAL = 'decimal';
	case BOOL = 'bool';
	case STRING = 'string';
	case TEXT = 'text';
	case BINARY = 'binary';
	case DATE = 'date';
	case DATETIME = 'datetime';
	case TIME = 'time';
	case JSON = 'json';
	case UUID = 'uuid';
}
