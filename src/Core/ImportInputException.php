<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

/** The input file itself is unusable (missing, unreadable, empty, bad header). Message is safe to show users. */
final class ImportInputException extends \RuntimeException
{
}
