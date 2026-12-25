<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use App\Application\Payments\DTOs\PaymentDTO;
use App\Domain\Payments\Events\PaymentAnnounced;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentNotice;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

/**
 * Payments of another module, in memory, read through the core's real reader
 *
 * @phpstan-require-extends ModuleTestCase
 */
trait FollowsPayments
{
    /** The id of the payment the tests talk about */
    protected const string FEE = '0197b1f0-0000-7000-8000-000000000001';

    /**
     * An account of each kind and the settings that send payments to them: «Banco» for transfers,
     * «Caja» for cash, and «Por clasificar» for the rest
     *
     * @return array{bank: string, cash: string, unclassified: string}
     */
    protected function accountsForPayments(): array
    {
        $accounts = [
            'bank' => $this->anAccount()->id,
            'cash' => $this->anAccount('Caja', AccountType::Cash)->id,
            'unclassified' => $this->anAccount('Por clasificar')->id,
        ];
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), ['transfer' => $accounts['bank'], 'cash' => $accounts['cash']], $accounts['unclassified']));

        return $accounts;
    }

    /**
     * The same where two write at once (WritesOnTwoConnections): the row of the module, which the core
     * writes the settings through, is undone with the test's own transaction
     *
     * @return array{bank: string, cash: string, unclassified: string}
     */
    protected function accountsOnTwoConnections(): array
    {
        $accounts = [
            'bank' => $this->anAccount()->id,
            'cash' => $this->anAccount('Caja', AccountType::Cash)->id,
            'unclassified' => $this->anAccount('Por clasificar')->id,
        ];
        $settings = new TreasurySettings(StartMonth::of(1), ['transfer' => $accounts['bank'], 'cash' => $accounts['cash']], $accounts['unclassified']);
        $this->app->instance(TreasurySettingsInterface::class, new readonly class($settings) implements TreasurySettingsInterface
        {
            public function __construct(private TreasurySettings $settings) {}

            public function current(): TreasurySettings
            {
                return $this->settings;
            }

            public function canChangeStartMonth(): bool
            {
                return false;
            }

            public function save(TreasurySettings $settings, TreasurySettings $read): void {}
        });

        return $accounts;
    }

    /**
     * Once there is a fiscal year: the ledger follows the payments of the source
     */
    protected function followPayments(): void
    {
        $sources = app(PaymentSourcesInterface::class);
        $sources->activate(InMemoryPaymentSource::TYPE, $sources->preview(InMemoryPaymentSource::TYPE)->read, null);
    }

    /**
     * What the source says from now on, without announcing it
     */
    protected function paid(
        int $cents = 3_000,
        string $on = '2026-03-10',
        PaymentMethod $method = PaymentMethod::BankTransfer,
        string $concept = 'Cuota 2026',
        string $id = self::FEE,
        string $payer = 'Ana Pérez',
    ): void {
        InMemoryPaymentSource::put(new PaymentDTO($id, $cents, $on, $method, $concept), $payer);
    }

    /**
     * What the core tells once the change of the other module is saved
     */
    protected function announce(PaymentNotice $notice, string $id = self::FEE): void
    {
        event(new PaymentAnnounced(InMemoryPaymentSource::TYPE, $id, $notice));
    }

    protected function annulAtItsSource(string $id = self::FEE): void
    {
        InMemoryPaymentSource::remove($id);
        $this->announce(PaymentNotice::Withdrawn, $id);
    }

    protected function payment(string $id = self::FEE): ?TreasuryPaymentModel
    {
        return TreasuryPaymentModel::query()->where('source_id', $id)->first();
    }

    /**
     * What the ledger has of the payments, in the order it was written: day, cents with their sign,
     * account and concept
     *
     * @return list<array{string, int, string, string}>
     */
    protected function entered(): array
    {
        return array_values(TreasuryEntryModel::query()->whereNotNull('payment_id')->orderBy('id')->get()
            ->map(static fn (TreasuryEntryModel $entry): array => [
                $entry->occurred_on->format('Y-m-d'), $entry->effect_cents, $entry->account->name, $entry->concept,
            ])
            ->all());
    }

    protected function theEntry(): TreasuryEntryModel
    {
        return TreasuryEntryModel::query()->whereNotNull('payment_id')->whereNull('reverses_entry_id')->whereDoesntHave('reversals')->sole();
    }
}
