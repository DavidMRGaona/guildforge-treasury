<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Whoever did something in the treasury goes by the public name and never by the account name: without a
 * public name, as the core's PublicName::isMissing() says, the page says just that.
 */
final class PersonNameTest extends ModuleTestCase
{
    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_the_public_name_is_shown(): void
    {
        $this->assertSame('Ana', TreasuryTexts::person(UserModel::factory()->create(['name' => 'Ana Account', 'display_name' => 'Ana'])));
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['   '])]
    #[TestWith(["\u{A0}"])]
    #[TestWith(["\t\u{A0}\u{3000} "])]
    public function test_without_a_public_name_it_says_so(?string $none): void
    {
        $this->assertSame('Cuenta sin nombre público', TreasuryTexts::person(UserModel::factory()->create(['name' => 'Ana Account', 'display_name' => $none])));
    }
}
