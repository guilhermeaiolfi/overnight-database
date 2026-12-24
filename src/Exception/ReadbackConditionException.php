<?php

declare(strict_types=1);

namespace ON\Database\Exception;

use RuntimeException;

/** A matched key still exists but its stored row failed the requested postcondition. */
final class ReadbackConditionException extends RuntimeException implements DatabaseException
{
}
