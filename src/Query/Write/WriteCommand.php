<?php

declare(strict_types=1);

namespace ON\Database\Query\Write;

use ON\Database\Database;

interface WriteCommand
{
	/** @internal Dispatch through Database::execute(). */
	public function executeOn(Database $database): WriteResult;
}
