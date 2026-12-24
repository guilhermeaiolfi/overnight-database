<?php

declare(strict_types=1);

namespace ON\Database\Query\Write;

use InvalidArgumentException;
use ON\Database\Database;
use ON\Database\Sql\UpdateReadbackExecutor;

/** A multi-statement UPDATE returning the stored values after immediate triggers. */
final readonly class UpdateReadback implements WriteCommand
{
	/** @var non-empty-list<string> */
	public array $key;

	/** @param list<string> $key Physical columns of one stable, non-null unique key. */
	public function __construct(public PersistenceCommand $update, array $key)
	{
		if ($update->operation !== WriteOperation::UPDATE || $update->returning === []) {
			throw new InvalidArgumentException('Readback requires an UPDATE with a returning projection.');
		}
		if ($key === [] || in_array('*', $key, true)) {
			throw new InvalidArgumentException('Readback requires a list of unique key columns.');
		}
		foreach ([...$key, ...$update->returning] as $column) {
			if (trim($column) === '') {
				throw new InvalidArgumentException('Readback requires physical column names.');
			}
		}
		$this->key = $key;
	}

	public function executeOn(Database $database): WriteResult
	{
		return (new UpdateReadbackExecutor($database))->execute($this);
	}
}
