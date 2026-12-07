<?php

declare(strict_types=1);

namespace App\Setup;

/** A migration did not run through. The tracking table records only versions that ran. */
final class MigrationFailed extends \RuntimeException
{
}
