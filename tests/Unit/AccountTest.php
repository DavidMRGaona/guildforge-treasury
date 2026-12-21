<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Iban;
use PHPUnit\Framework\TestCase;

final class AccountTest extends TestCase
{
    public function test_only_a_bank_has_an_iban(): void
    {
        $iban = Iban::fromString('ES9121000418450200051332');

        $this->assertSame($iban, (new Account('a', CatalogueName::fromString('Banco'), AccountType::Bank, $iban, 1, true))->iban);
        $this->expectException(InvalidArgumentException::class);

        new Account('a', CatalogueName::fromString('Caja'), AccountType::Cash, $iban, 1, true);
    }

    public function test_only_a_bank_can_be_overdrawn(): void
    {
        $this->assertTrue(AccountType::Bank->canBeOverdrawn());
        $this->assertFalse(AccountType::Cash->canBeOverdrawn());
    }
}
