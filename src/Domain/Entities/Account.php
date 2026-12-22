<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Iban;

/**
 * Where the association keeps its money: a cash box or a bank account. One that has been used is
 * never deleted, only switched off.
 */
final readonly class Account
{
    /**
     * @throws InvalidArgumentException when a cash box is given an IBAN
     */
    public function __construct(
        public string $id,
        public CatalogueName $name,
        public AccountType $type,
        public ?Iban $iban,
        public int $sort,
        public bool $isActive,
    ) {
        if ($iban instanceof Iban && $type !== AccountType::Bank) {
            throw new InvalidArgumentException('Only a bank account has an IBAN');
        }
    }

    /**
     * What tells whether somebody changed it since it was read. Its place in the list is left out:
     * dragging it there is no change to what the form holds
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize([$this->name->value, $this->type->value, $this->iban?->value, $this->isActive]));
    }
}
