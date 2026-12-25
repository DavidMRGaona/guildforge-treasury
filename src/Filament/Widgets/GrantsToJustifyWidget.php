<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Widgets;

use App\Application\Services\DashboardWidgetConfigServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Concerns\ChecksPermissions;
use DateTimeImmutable;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\GrantRemindersInterface;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;

/**
 * The grants whose justification is due soon, from when the reminders begin, and those overdue, which
 * nobody is reminded of any more. Two columns alone, so it fits any width.
 */
final class GrantsToJustifyWidget extends TableWidget
{
    use ChecksPermissions;

    protected static ?int $sort = 17;

    protected int|string|array $columnSpan = 'full';

    /**
     * Whether the dashboard has it when it is loaded: with none due there is nothing to show
     */
    public static function canView(): bool
    {
        return self::userCan(TreasuryPermissions::VIEW_ANY) && self::due()->exists();
    }

    /**
     * Filament asks canView() again at every request of the widget. Once it is on the page only the
     * permission counts: when the last grant is justified meanwhile, the table is empty, not forbidden.
     */
    #[Unexposed]
    public function bootCanAuthorizeAccess(): void
    {
        abort_unless(self::userCan(TreasuryPermissions::VIEW_ANY), 403);
    }

    public function table(Table $table): Table
    {
        $limit = app(DashboardWidgetConfigServiceInterface::class)->getLimit(self::class, 5);

        return $table
            ->heading($this->text('title'))
            ->emptyStateHeading($this->text('empty'))
            ->query(static fn (): Builder => self::due())
            ->columns([
                TextColumn::make('granter')
                    ->label(TreasuryTexts::text('grants.fields.grant'))
                    ->description(static fn (TreasuryGrantModel $record): string => $record->reference)
                    ->wrap(),
                TextColumn::make('justify_by')
                    ->label(TreasuryTexts::text('grants.fields.justify_by_short'))
                    ->date('d/m/Y')
                    ->color(static fn (TreasuryGrantModel $record): string => match (true) {
                        self::daysLeft($record) < 0 => 'danger',
                        self::daysLeft($record) <= min(GrantRemindersInterface::DAYS) => 'warning',
                        default => 'gray',
                    })
                    ->description($this->left(...))
                    ->wrap(),
            ])
            ->recordUrl(static fn (TreasuryGrantModel $record): string => TreasuryGrantResource::getUrl('view', ['record' => $record]))
            ->defaultSort('justify_by')
            ->paginated([$limit])
            ->defaultPaginationPageOption($limit);
    }

    /**
     * @return Builder<TreasuryGrantModel>
     */
    private static function due(): Builder
    {
        return TreasuryGrantModel::query()
            ->where('status', GrantStatus::Granted->value)
            ->whereDate('justify_by', '<=', self::today()->modify('+'.max(GrantRemindersInterface::DAYS).' days')->format('Y-m-d'));
    }

    private function left(TreasuryGrantModel $record): string
    {
        $days = self::daysLeft($record);

        return trans_choice('treasury::messages.widgets.grants.'.($days < 0 ? 'overdue' : 'left'), abs($days));
    }

    private static function daysLeft(TreasuryGrantModel $record): int
    {
        return (int) self::today()->diff(new DateTimeImmutable((string) $record->justify_by?->format('Y-m-d')))->format('%r%a');
    }

    /**
     * The day people see, at midnight as the days stored
     */
    private static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable(app(TimezoneServiceInterface::class)->today()->format('Y-m-d'));
    }

    private function text(string $key): string
    {
        return TreasuryTexts::text('widgets.grants.'.$key);
    }
}
