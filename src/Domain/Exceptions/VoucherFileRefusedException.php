<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use RuntimeException;

/**
 * The file of a voucher was not stored, and so nothing was saved
 */
final class VoucherFileRefusedException extends RuntimeException
{
    private function __construct(
        string $message,
        /** The place of the voucher in the list, from zero; null when it is about them all */
        public readonly ?int $place,
        /** What the store said; null when there were too many */
        public readonly PrivateFileRefusedException|PrivateFileUnavailableException|null $cause,
    ) {
        parent::__construct($message);
    }

    public static function by(PrivateFileRefusedException|PrivateFileUnavailableException $cause, int $place): self
    {
        return new self('The store did not take the file of a voucher', $place, $cause);
    }

    public static function tooMany(): self
    {
        return new self('Too many new files at once', null, null);
    }
}
