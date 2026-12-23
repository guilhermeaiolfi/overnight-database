<?php

declare(strict_types=1);

namespace ON\Database\Schema\Ddl;

use ON\Database\Schema\TableAlteration;
use ON\Database\Schema\TableSchema;

interface DdlCompilerInterface
{
	public function compileCreate(TableSchema $table, bool $ifNotExists = false): DdlPlan;

	public function compileAlter(TableAlteration $alteration): DdlPlan;

	public function compileRename(string $from, string $to): DdlPlan;

	public function compileDrop(string $table, bool $ifExists = false): DdlPlan;
}
