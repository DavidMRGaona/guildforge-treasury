<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Application\DTOs\AccountChecksDTO;
use Modules\Treasury\Application\Services\BalanceCheckStandingsInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\TellsWhenRowIsGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;

final class ListTreasuryAccounts extends ListRecords
{
    use HasKnowledgeGuideAction;
    use KeepsToAPageWithRows;
    use TellsWhenRowIsGone;

    protected static string $resource = TreasuryAccountResource::class;

    /** @var array<string, Money>|null worked out once per request */
    private ?array $balances = null;

    /** @var array<string, AccountChecksDTO>|null worked out once per request */
    private ?array $checks = null;

    /** Read once per request */
    private ?TreasurySettings $settings = null;

    public function balanceOf(string $accountId): Money
    {
        $this->balances ??= app(TreasuryBalancesInterface::class)->accounts();

        return $this->balances[$accountId] ?? Money::zero();
    }

    public function settings(): TreasurySettings
    {
        return $this->settings ??= app(TreasurySettingsInterface::class)->current();
    }

    /**
     * The last day an account squared with the ledger, or why there is none
     */
    public function squaredOn(string $accountId): string
    {
        if ($this->isUnclassified($accountId)) {
            return '—';
        }

        $checks = $this->checksOf($accountId);

        return $checks?->squaredOn?->format('d/m/Y') ?? TreasuryTexts::text($checks instanceof AccountChecksDTO ? 'accounts.never_squared' : 'accounts.never_checked');
    }

    /**
     * «-3,50 € el 15/01/2027», when the last day checked does not square
     */
    public function offSince(string $accountId): ?string
    {
        $checks = $this->isUnclassified($accountId) ? null : $this->checksOf($accountId);

        return $checks?->offOn instanceof \DateTimeImmutable && $checks->offBy instanceof Money
            ? TreasuryTexts::text('accounts.off_since', ['difference' => TreasuryTexts::signedMoney($checks->offBy), 'day' => $checks->offOn->format('d/m/Y')])
            : null;
    }

    public function getTitle(): string
    {
        return TreasuryAccountResource::getNavigationLabel();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make(), ChangeHistory::deletedBalanceChecks(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')])];
    }

    protected function goneText(): string
    {
        return 'accounts.gone';
    }

    /**
     * The one for payments not classified yet: nothing behind it to compare with
     */
    private function isUnclassified(string $accountId): bool
    {
        return $this->settings()->unclassifiedAccountId === $accountId;
    }

    private function checksOf(string $accountId): ?AccountChecksDTO
    {
        $this->checks ??= app(BalanceCheckStandingsInterface::class)->summaries();

        return $this->checks[$accountId] ?? null;
    }
}
