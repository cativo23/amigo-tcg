<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Exceptions;

use App\Modules\Catalog\Exceptions\Concerns\SanitizesLogMessages;
use RuntimeException;

/**
 * The catalog provider gives a card the number another card of the set
 * already holds. Asking again returns the same answer, so it is permanent.
 */
final class DuplicateCardNumberException extends RuntimeException
{
    use SanitizesLogMessages;

    public static function forCard(string $tcgdexCardId, string $localId): self
    {
        return new self(sprintf(
            'Card [%s] has number [%s], which another card of its set already holds.',
            self::sanitizeForLog($tcgdexCardId),
            self::sanitizeForLog($localId),
        ));
    }
}
