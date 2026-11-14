<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use RuntimeException;

/** Thrown at the end of a check that must keep nothing (AdmitStudent::check), so its transaction rolls back. */
final class CheckedRollback extends RuntimeException {}
