<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use RuntimeException;

/** A sale that must not be recorded; the message is shown to the collector. */
final class SaleRefused extends RuntimeException {}
