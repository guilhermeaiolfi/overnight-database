<?php

declare(strict_types=1);

namespace ON\Database\Exception;

use RuntimeException;

final class UnsupportedOperationException extends RuntimeException implements DatabaseException
{
}
