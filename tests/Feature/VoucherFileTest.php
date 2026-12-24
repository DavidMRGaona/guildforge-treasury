<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\PrivateFiles\PrivateFileKind;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The file of a voucher is handed over by the site, to whoever sees the ledger in the panel
 */
final class VoucherFileTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->firstYear();
    }

    #[TestWith([TreasuryPermissions::VIEW_ANY])]
    #[TestWith([TreasuryPermissions::MANAGE])]
    #[TestWith([TreasuryPermissions::CLOSE])]
    public function test_whoever_sees_the_ledger_opens_it(string $permission): void
    {
        $id = $this->withFile('F-123');
        $this->actingAs($this->userWith($permission));

        $response = $this->opened($id)->assertOk();

        $this->assertSame('%PDF-1.4 factura', $response->streamedContent());
        $response->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('inline; filename="2026-03-01 Compra de dados F-123.pdf"', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_an_image_opens_as_what_it_is_and_without_a_number_its_name_does_without(): void
    {
        $id = $this->withFile(null, PrivateFileKind::Jpeg);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));

        $response = $this->opened($id)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('"2026-03-01 Compra de dados.jpg"', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_a_long_concept_never_leaves_out_the_number_of_the_document(): void
    {
        $id = $this->idOf($this->anEntry(concept: str_repeat('Compra de dados ', 12), vouchers: [new Voucher(null, null, 'F-123', file: $this->aFile())])->id);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));

        $name = (string) $this->opened($id)->assertOk()->headers->get('Content-Disposition');
        $this->assertStringContainsString('"2026-03-01 Compra de dados Compra', $name);
        $this->assertStringContainsString(' F-123.pdf"', $name);
    }

    /**
     * What there is and what there is not answer the same to whoever may not see it
     */
    public function test_whoever_may_not_see_it_learns_nothing(): void
    {
        $id = $this->withFile();
        $withoutPanel = $this->userWith(TreasuryPermissions::VIEW_ANY);
        $withoutPanel->roles()->detach($withoutPanel->roles()->where('name', 'editor')->pluck('roles.id'));
        $this->assertFalse($withoutPanel->canAccessPanel(filament()->getPanel('admin') ?? $this->fail('No panel')));
        $this->assertTrue(Gate::forUser($withoutPanel)->allows('viewAny', TreasuryEntryModel::class));

        foreach ([$this->userWith(), $withoutPanel] as $user) {
            $this->actingAs($user);
            $there = $this->opened($id)->assertNotFound();
            $missing = $this->opened(Str::uuid7()->toString())->assertNotFound();
            $this->assertSame($missing->headers->get('X-Robots-Tag'), $there->headers->get('X-Robots-Tag'));
            $this->assertSame($missing->getContent(), $there->getContent());
        }

        auth()->logout();
        $this->opened($id)->assertRedirect();
    }

    public function test_what_is_not_there_is_not_found(): void
    {
        $link = $this->idOf($this->anEntry(vouchers: [new Voucher(null, 'https://example.com')])->id);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));

        foreach ([$link, Str::uuid7()->toString(), 'nada', '1'] as $id) {
            $this->opened($id)->assertNotFound();
        }
    }

    public function test_one_that_waits_with_its_payment_is_opened_with_what_the_payment_says(): void
    {
        $id = $this->withFile('F-9');
        TreasuryPaymentSourceModel::query()->create(['type' => 'club.cuota', 'label' => 'Cuotas']);
        $payment = TreasuryPaymentModel::query()->create(['source_type' => 'club.cuota', 'source_id' => '1', 'state' => 'before_start', 'paid_on' => '2025-12-31', 'concept' => 'Cuota 2025', 'amount_cents' => 3_000]);
        TreasuryVoucherModel::query()->whereKey($id)->update(['entry_id' => null, 'payment_id' => $payment->id]);

        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $response = $this->opened($id)->assertOk();
        $this->assertStringContainsString('"2025-12-31 Cuota 2025 F-9.pdf"', (string) $response->headers->get('Content-Disposition'));

        $this->actingAs($this->userWith());
        $this->opened($id)->assertNotFound();
    }

    public function test_the_permission_is_asked_every_time(): void
    {
        $id = $this->withFile();
        $user = $this->userWith(TreasuryPermissions::MANAGE);
        $this->actingAs($user);
        $this->opened($id)->assertOk();

        $this->stopManaging($user);
        $this->app->forgetScopedInstances();

        $this->opened($id)->assertNotFound();
    }

    #[TestWith([ImpersonationMode::ReadOnly])]
    #[TestWith([ImpersonationMode::Simulate])]
    public function test_it_is_read_while_impersonating(ImpersonationMode $mode): void
    {
        $id = $this->withFile();
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $this->impersonating($mode);

        $this->opened($id)->assertOk();
    }

    public function test_a_store_that_does_not_answer_is_said(): void
    {
        $id = $this->withFile();
        $this->store()->unavailable = true;
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));

        $this->opened($id)->assertServiceUnavailable()->assertSee('No se ha podido abrir el justificante');
    }

    private function withFile(?string $number = null, PrivateFileKind $kind = PrivateFileKind::Pdf): string
    {
        return $this->idOf($this->anEntry(concept: 'Compra de dados', vouchers: [new Voucher(null, null, $number, file: $this->aFile(kind: $kind))])->id);
    }

    private function idOf(string $entryId): string
    {
        return TreasuryVoucherModel::query()->where('entry_id', $entryId)->sole()->id;
    }

    /**
     * @return TestResponse<Response>
     */
    private function opened(string $id): TestResponse
    {
        return $this->get(route('treasury.vouchers.file', ['voucher' => $id]));
    }
}
