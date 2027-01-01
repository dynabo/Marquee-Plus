<?php

declare(strict_types=1);

namespace App\Plex\Import;

use RuntimeException;

/** Raised only between operations, outside per-poster error handling. */
final class ImportCancelled extends RuntimeException
{
}
