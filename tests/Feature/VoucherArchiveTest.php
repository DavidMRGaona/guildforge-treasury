<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\KeepsVoucherArchives;
use Modules\Treasury\Tests\Support\ReadsNotices;
use Modules\Treasury\Tests\Support\SpendsGrants;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The ZIP of the vouchers of a grant is handed over by the site, to whoever may export its account
 */
final class VoucherArchiveTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use KeepsVoucherArchives;
    use ReadsNotices;
    use SpendsGrants;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Grant $grant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryGrantResource::class]);
        $this->firstYear();
        $this->grant = $this->aGrant();
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile('F-1')]);
        app(VoucherArchivesInterface::class)->request($this->grant->id, null);
    }

    public function test_whoever_may_export_the_account_downloads_it(): void
    {
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));

        $response = $this->download()->assertOk();

        $bytes = $response->streamedContent();
        $this->assertSame(['Relación de justificantes.xlsx', '001 2026-03-01 Dados F-1.pdf'], array_keys($this->unpacked($bytes)));
        $response->assertHeader('Content-Type', 'application/zip')
            ->assertHeader('Content-Length', (string) strlen($bytes))
            ->assertHeader('Content-Disposition', 'attachment; filename="justificantes-ayuntamiento-202614.zip"')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * The permission is asked for each time, and the answer is the one of a grant that is not there
     */
    public function test_whoever_may_not_learns_nothing(): void
    {
        $withoutPanel = $this->userWith(TreasuryPermissions::VIEW_ANY);
        $withoutPanel->roles()->detach($withoutPanel->roles()->where('name', 'editor')->pluck('roles.id'));
        $this->assertTrue(Gate::forUser($withoutPanel)->allows('exportAny', TreasuryGrantModel::class));

        foreach ([$this->userWith(), $withoutPanel, $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE)] as $user) {
            $this->actingAs($user);
            $this->assertSame($this->download(Str::uuid7()->toString())->assertNotFound()->getContent(), $this->download()->assertNotFound()->getContent());
        }

        auth()->logout();
        $this->download()->assertRedirect();
    }

    public function test_a_grant_that_is_not_there_is_not_found(): void
    {
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));

        foreach ([Str::uuid7()->toString(), 'nada', '1'] as $id) {
            $this->download($id)->assertNotFound();
        }
    }

    public function test_one_that_is_gone_leads_to_where_another_is_asked_for(): void
    {
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        DB::table('treasury_entries')->update(['concept' => 'Otro']);

        $this->download()->assertRedirect(TreasuryGrantResource::getUrl('view', ['record' => $this->grant->id, 'action' => 'voucherArchive']));

        $this->assertSame(['Ese ZIP ya no está'], $this->notices());
        $this->assertSame([], $this->archiveFiles());
    }

    /**
     * @return TestResponse<Response>
     */
    private function download(?string $grantId = null): TestResponse
    {
        return $this->get('/admin/tesoreria/subvenciones/'.($grantId ?? $this->grant->id).'/justificantes');
    }
}
