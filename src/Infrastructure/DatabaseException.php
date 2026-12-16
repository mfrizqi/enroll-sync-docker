<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure;

/** Message is safe to show to users; the underlying PDOException goes to the log only. */
final class DatabaseException extends \RuntimeException
{
}
