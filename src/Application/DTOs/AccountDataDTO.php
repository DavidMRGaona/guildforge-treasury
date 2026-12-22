<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\AccountType;

/**
 * What is written of a treasury account, as typed: the service trims and checks it
 */
final readonly class AccountDataDTO
{
    /**
     * @param  string|null  $iban  only for a bank; left out for a cash box
     */
    public function __construct(
        public string $name,
        public AccountType $type,
        public ?string $iban = null,
        public bool $isActive = true,
    ) {}
}
