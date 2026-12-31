<?php

declare(strict_types=1);

namespace ON\Database\Schema\Builder;

use Closure;
use ON\Database\ConnectionInterface;
use ON\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Database\Schema\Ddl\DdlCompilerInterface;
use ON\Database\Schema\Introspector\SchemaIntrospectorFactory;
use ON\Database\Schema\Introspector\SchemaIntrospectorInterface;
use ON\Database\Sql\Dialect\DialectFactory;
use ON\Database\Sql\Dialect\DialectInterface;

/**
 * Schema entry point returning table-scoped handles ($schema->table('users')).
 */
final class SchemaBuilder
{
	private readonly DialectInterface $dialect;

	private ?DdlCompilerInterface $compiler = null;

	private ?SchemaIntrospectorInterface $introspector = null;

	public function __construct(
		private readonly ConnectionInterface $connection,
		?DialectInterface $dialect = null,
		?DdlCompilerInterface $compiler = null,
		?SchemaIntrospectorInterface $introspector = null,
		private readonly ?Closure $onChange = null,
	) {
		$this->dialect = $dialect ?? DialectFactory::forConnection($connection);
		$this->compiler = $compiler;
		$this->introspector = $introspector;
	}

	public function table(string $name): SchemaTable
	{
		return new SchemaTable(
			$this->connection,
			$this->compiler(),
			$this->introspector(),
			$name,
			$this->onChange,
		);
	}

	public function hasTable(string $name): bool
	{
		return $this->table($name)->exists();
	}

	private function compiler(): DdlCompilerInterface
	{
		return $this->compiler ??= DdlCompilerFactory::forDialect($this->dialect);
	}

	private function introspector(): SchemaIntrospectorInterface
	{
		return $this->introspector ??= SchemaIntrospectorFactory::forConnection($this->connection);
	}
}
