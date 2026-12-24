<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Modules\Treasury\Domain\ValueObjects\Voucher;

/**
 * The link of a voucher: one that can be used, or none when it has its file. The field is not marked
 * as required, since what is missing may be either of the two.
 */
final class VoucherLinkRule implements ValidationRule
{
    /** Asked of an empty field too */
    public bool $implicit = true;

    public function __construct(
        private readonly bool $hasFile,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $isBlank = $value === null || (is_string($value) && trim($value) === '');

        if ($isBlank && ! $this->hasFile) {
            $fail(TreasuryTexts::text('vouchers.validation.nothing'));
        }

        if (! $isBlank && Voucher::link($value) === null) {
            $fail(TreasuryTexts::text('vouchers.validation.url'));
        }
    }
}
