<?php

declare(strict_types=1);

namespace ON\Database\Pdo;

use PDO;

/** @internal */
final readonly class SqlServerDriver extends Driver
{
	public const array STATEMENT_OPTIONS = [PDO::ATTR_EMULATE_PREPARES => false];
	public const string SAVEPOINT = 'SAVE TRANSACTION';
	public const ?string RELEASE_SAVEPOINT = null;
	public const string ROLLBACK_TO_SAVEPOINT = 'ROLLBACK TRANSACTION';
}
