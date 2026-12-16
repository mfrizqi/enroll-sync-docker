<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure;

/** Another import held the lock for too long. Nothing was written. */
final class ImportBusyException extends DatabaseException
{
}
