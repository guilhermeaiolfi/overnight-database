<?php

declare(strict_types=1);

namespace ON\Database\Schema\Introspector;

use ON\Database\ConnectionInterface;
use ON\Database\Schema\TableSchema;

interface SchemaIntrospectorInterface
{
	public function tableExists(ConnectionInterface $connection, string $qualifiedTable): bool;

	public function introspectTable(ConnectionInterface $connection, string $qualifiedTable): ?TableSchema;
}
