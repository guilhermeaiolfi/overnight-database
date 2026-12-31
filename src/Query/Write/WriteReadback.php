<?php

declare(strict_types=1);

namespace ON\Database\Query\Write;

use ON\Database\Query\SelectBuilder;

/** How to verify rows on the same database snapshot as a write. */
enum WriteReadback
{
	case Standard;
	case Locked;

	/** @return list<array<string, mixed>> */
	public function fetch(SelectBuilder $query): array
	{
		return $this === self::Locked ? $query->fetchAllForUpdate() : $query->fetchAll();
	}
}
