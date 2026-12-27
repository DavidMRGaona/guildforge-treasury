<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Domain\Archives\VoucherArchiveRules;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ViewTreasuryGrant;
use Modules\Treasury\Filament\Support\VoucherArchiveAction;
use Modules\Treasury\Infrastructure\Archives\VoucherArchivePreparation;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherArchiveModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;
use Modules\Treasury\Notifications\GrantDeadlineNotification;
use Modules\Treasury\Notifications\VoucherArchiveNotification;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\KeepsVoucherArchives;
use Modules\Treasury\Tests\Support\ReadsNotices;
use Modules\Treasury\Tests\Support\SpendsGrants;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use Modules\Treasury\TreasuryServiceProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Descargar los justificantes» on the page of a grant, and the notice of what became of it
 */
final class VoucherArchivePanelTest extends ModuleTestCase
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

    private UserModel $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryGrantResource::class]);
        $this->firstYear();
        $this->grant = $this->aGrant();
        $this->user = $this->userWith(TreasuryPermissions::VIEW_ANY);
        $this->actingAs($this->user);
    }

    public function test_it_is_prepared_and_downloaded_from_the_same_dialog(): void
    {
        Queue::fake();
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile('F-1'), new Voucher(null, 'https://example.com')]);
        $this->spent($this->grant, 1_000);

        $page = $this->dialog();
        $this->assertSays($page, ['1 fichero, 1 KB.', '1 justificante es solo un enlace y no va en el ZIP. 1 gasto no tiene justificante. La hoja que va dentro dice cuáles son.']);
        $this->assertSame('Preparar el ZIP', $this->submit($page));

        $page->callMountedAction();
        $this->assertSays($page, ['Se está preparando', 'wire:poll']);
        $this->assertNull($this->submit($page));

        app(VoucherArchivePreparation::class)->prepare(TreasuryVoucherArchiveModel::query()->sole()->id, null);
        $page->call('$refresh');
        $this->assertSays($page, ['Se puede descargar hasta el 18/06/2026 1', route('treasury.grants.vouchers', ['grant' => $this->grant->id])], ['wire:poll', 'Se está preparando']);
        $this->assertNull($this->submit($page));
        $this->assertSame([], $this->notices());
    }

    public function test_it_says_which_file_cannot_be_read(): void
    {
        $entry = $this->spent($this->grant, 1_000, concept: 'Dados <b>', vouchers: [$this->withFile('F-1'), $this->withFile('F-2')]);
        unset($this->store()->files[(string) TreasuryVoucherModel::query()->where('document_number', 'F-2')->value('file_path')]);

        $page = $this->dialog()->callMountedAction();

        $this->assertSays($page, ['no se puede leer este fichero', '01/03/2026 Dados &lt;b&gt; F-2', TreasuryEntryResource::getUrl('view', ['record' => $entry->id])], ['F-1']);
        $this->assertSame('Volver a intentarlo', $this->submit($page));

        // Taken out meanwhile, it is not told any more
        $this->replaceVouchers($entry->id, [TreasuryVoucherModel::query()->where('document_number', 'F-1')->sole()->voucher()]);
        $page->call('$refresh');
        $this->assertSays($page, ['No se ha podido preparar. Vuelve a intentarlo.'], ['F-2']);
        $page->callMountedAction();
        $this->assertSays($page, ['Listo.']);
    }

    public function test_it_says_that_the_store_does_not_answer(): void
    {
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile('F-1'), $this->withFile('F-2'), $this->withFile('F-3')]);
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile('F-4')], on: '2026-03-02');
        $this->store()->unavailable = true;

        // Which ones failed too: when they are lost for good, trying later never helps. It is not said to
        // take them out at once, since it may be the store
        $this->assertSays($this->dialog()->callMountedAction(), ['ahora no se pueden leer los ficheros guardados', 'Puede que los demás no se hayan probado', 'F-1', 'F-2', 'F-3', 'Si más tarde siguen fallando los mismos'], ['F-4', 'Si tampoco se abre allí']);
    }

    public function test_there_may_be_nothing_to_download(): void
    {
        $page = $this->dialog();
        $this->assertSays($page, ['Esta subvención no tiene gastos imputados.']);
        $this->assertNull($this->submit($page));

        $this->spent($this->grant, 1_000);
        $page = $this->dialog();
        $this->assertSays($page, ['así que no hay nada que descargar'], ['La hoja que va dentro']);
        $this->assertNull($this->submit($page));
        // Asked for anyway
        $page->callMountedAction();
        $this->assertDatabaseCount('treasury_voucher_archives', 0);

        $this->spent($this->grant, 1_000, vouchers: [$this->withFile()]);
        TreasuryVoucherModel::query()->update(['file_bytes' => VoucherArchiveRules::MAX_BYTES * 2]);
        $page = $this->dialog();
        $this->assertSays($page, ['Los ficheros ocupan 400,0 MB y el máximo es 200,0 MB.']);
        $this->assertNull($this->submit($page));
    }

    public function test_only_whoever_exports_the_account_of_one_that_was_granted_has_it(): void
    {
        $requested = $this->aGrant(status: GrantStatus::Requested, reference: '2026/99');
        Livewire::test(ViewTreasuryGrant::class, ['record' => $requested->id])->assertActionHidden(VoucherArchiveAction::NAME);

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        Livewire::test(ViewTreasuryGrant::class, ['record' => $this->grant->id])->assertActionHidden(VoucherArchiveAction::NAME);
    }

    public function test_nothing_is_prepared_while_impersonating(): void
    {
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile()]);
        $page = $this->dialog();
        $this->assertFalse(ReadOnlyActions::allows($page->instance()->getAction(VoucherArchiveAction::NAME) ?? $this->fail()));
        $this->impersonating();

        $page->callMountedAction();

        $this->assertSame(['No se puede preparar mientras impersonas a otra persona.'], $this->notices());
        $this->assertDatabaseCount('treasury_voucher_archives', 0);

        $this->impersonating(ImpersonationMode::ReadOnly);
        $this->dialog()->callMountedAction();
        $this->assertDatabaseCount('treasury_voucher_archives', 0);
    }

    public function test_whoever_asked_is_told_in_the_bell_alone(): void
    {
        $this->userWith(TreasuryPermissions::VIEW_ANY, TreasuryPermissions::MANAGE);
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile()]);

        $this->dialog()->callMountedAction();

        $notice = DB::table('site_notifications')->sole();
        $this->assertSame([(string) $this->user->id, 'Ya puedes descargar los justificantes', $this->path()], [$notice->user_id, $notice->title, $notice->url]);
        $this->assertStringStartsWith($this->grantLabel().': hasta el 18/06/2026 1', $notice->body);
        $category = app(MailCategoryRegistryInterface::class)->find(TreasuryServiceProvider::MAIL_VOUCHERS) ?? $this->fail();
        $this->assertSame([true, false], [$category->site, $category->mail]);
        // It leads to the dialog, already open
        $this->get($this->path())->assertOk();
    }

    public function test_whoever_asked_is_told_when_it_fails(): void
    {
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile()]);
        $this->store()->unavailable = true;

        $this->dialog()->callMountedAction();

        $notice = DB::table('site_notifications')->sole();
        $this->assertSame(['No se han podido preparar los justificantes', $this->grantLabel().': entra para ver qué ha pasado.'], [$notice->title, $notice->body]);
    }

    public function test_whoever_may_not_download_it_any_more_is_not_told(): void
    {
        Queue::fake();
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile()]);
        $this->dialog()->callMountedAction();
        $other = $this->userWith(TreasuryPermissions::MANAGE);
        // Its job runs the notices at once
        config()->set('queue.default', 'sync');
        Queue::swap(app('queue'));

        app(VoucherArchivePreparation::class)->prepare(TreasuryVoucherArchiveModel::query()->sole()->id, (string) $other->id);

        $this->assertDatabaseCount('site_notifications', 0);
    }

    /**
     * Whoever does not want to hear of the deadline still asked for this
     */
    public function test_whoever_muted_the_deadlines_of_the_grant_is_told(): void
    {
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile()]);
        app(MailSubjectMuteServiceInterface::class)->mute($this->user, new MailSubjectDTO(GrantDeadlineNotification::SUBJECT_TYPE, $this->grant->id, 'Ayuntamiento', 'treasury::messages.grants.reminders.grant'));

        $this->dialog()->callMountedAction();

        $this->assertDatabaseCount('site_notifications', 1);
    }

    /**
     * The bell says how the grant is called: it goes with the other notices of the grant
     */
    public function test_a_name_taken_out_of_the_grant_goes_from_the_bell_too(): void
    {
        $this->editGrant($this->grant->id, $this->grantData($this->grant->activityId, data: ['granter' => 'Fundación Ana García']));
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile()]);
        $this->dialog()->callMountedAction();
        $this->assertDatabaseCount('site_notifications', 1);
        // What somebody muted keeps how it was called too
        $subject = (new VoucherArchiveNotification(TreasuryVoucherArchiveModel::query()->sole()->id, $this->grant->id))->mailSubject() ?? $this->fail();
        app(MailSubjectMuteServiceInterface::class)->mute($this->userWith(TreasuryPermissions::VIEW_ANY), $subject);

        $name = SearchedName::fromString('Ana García');
        app(NameRemovalInterface::class)->remove($name, array_map(static fn (NameMatchDTO $match): string => $match->key(), app(NameSearchInterface::class)->find([$name])), null);

        $this->assertDatabaseCount('site_notifications', 0);
        $this->assertDatabaseCount('user_mail_subject_mutes', 0);
    }

    /**
     * @return Testable<ViewTreasuryGrant>
     */
    private function dialog(): Testable
    {
        return Livewire::test(ViewTreasuryGrant::class, ['record' => $this->grant->id])->mountAction(VoucherArchiveAction::NAME);
    }

    /**
     * What the dialog that is open says. It is drawn outside the page, so it is asked for.
     *
     * @param  Testable<ViewTreasuryGrant>  $page
     * @param  list<string>  $said
     * @param  list<string>  $unsaid
     */
    private function assertSays(Testable $page, array $said, array $unsaid = []): void
    {
        $content = $page->instance()->getMountedAction()?->getModalContent();
        $this->assertInstanceOf(View::class, $content);
        $html = $content->render();

        foreach ($said as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach ($unsaid as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }

    /**
     * @param  Testable<ViewTreasuryGrant>  $page
     */
    private function submit(Testable $page): ?string
    {
        $label = $page->instance()->getMountedAction()?->getModalSubmitAction()?->getLabel();

        return $label instanceof Htmlable ? $label->toHtml() : $label;
    }

    private function path(): string
    {
        return TreasuryGrantResource::getUrl('view', ['record' => $this->grant->id, 'action' => VoucherArchiveAction::NAME], isAbsolute: false);
    }

    private function grantLabel(): string
    {
        return 'Ayuntamiento · 2026/14';
    }
}
