<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Modules\Treasury\Application\DTOs\StatementFileDTO;
use Modules\Treasury\Application\DTOs\StatementOutlineDTO;
use Modules\Treasury\Application\DTOs\StatementPreviewDTO;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\StatementColumn;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Throwable;

/**
 * «Importar extracto»: the file, what it is of and what importing it does. The service reads the
 * file again at each step and compares it with what there is then, so nothing shown is trusted.
 *
 * The upload is deleted when the dialog closes, however it does: the page says when (ForgetsStatement).
 */
final class ImportStatementAction
{
    public const string NAME = 'importStatement';

    /** Rows of a header are cut to this to choose among them */
    private const int ROW_LENGTH = 100;

    public static function make(): Action
    {
        /** @var view-string $view */
        $view = 'treasury::filament.statement-preview';

        return Action::make(self::NAME)
            ->label(self::text('label'))
            ->icon('heroicon-o-arrow-up-tray')
            ->authorize(self::isAllowed(...))
            ->modalHeading(self::text('heading'))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel(self::text('submit'))
            ->steps([
                Step::make('file')
                    ->label(self::text('steps.file'))
                    ->schema([
                        Select::make('account_id')
                            ->label(self::text('fields.account'))
                            ->options(self::accounts(...))
                            ->default(static fn (): ?string => count(self::accounts()) === 1 ? array_key_first(self::accounts()) : null)
                            ->native(false)
                            ->required(),
                        FileUpload::make('file')
                            ->label(self::text('fields.file'))
                            ->helperText(self::text('helpers.file', ['lines' => (string) StatementImportServiceInterface::MAX_LINES]))
                            ->storeFiles(false)
                            ->maxSize(intdiv(StatementImportServiceInterface::MAX_BYTES, 1024))
                            ->required()
                            ->rule(static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                $error = self::outlineOf($get('account_id'), $value)['error'];

                                if ($error !== null) {
                                    $fail($error);
                                }
                            }),
                    ])
                    ->afterValidation(static function (Get $get, Set $set): void {
                        $outline = self::outlineOf($get('account_id'), $get('file'))['outline'];
                        $set('file_account', count($outline->fileAccounts ?? []) === 1 ? '0' : null);
                        $set('is_this_account', false);
                        $set('others', []);
                        $set('header_row', $outline?->headerRow === null ? null : (string) $outline->headerRow);
                        self::fillColumns($outline?->columns, $set);
                    }),

                Step::make('contents')
                    ->label(self::text('steps.contents'))
                    ->schema([
                        TextEntry::make('is_of')
                            ->hiddenLabel()
                            ->state(static fn (Get $get): string => self::told($get)),
                        Radio::make('file_account')
                            ->label(self::text('fields.file_account'))
                            ->helperText(static fn (Get $get): string => self::text('helpers.file_account', ['name' => self::accountName($get)]))
                            ->options(static fn (Get $get): array => array_map(static fn (string $ending): string => self::text('ending', ['ending' => $ending]), self::outlineIn($get)->fileAccounts ?? []))
                            ->visible(static fn (Get $get): bool => (self::outlineIn($get)->fileAccounts ?? []) !== [])
                            ->required(),
                        Checkbox::make('is_this_account')
                            ->label(self::text('fields.is_this_account'))
                            ->visible(static fn (Get $get): bool => (self::outlineIn($get)->fileAccounts ?? []) !== [])
                            ->accepted()
                            ->required(),
                        Select::make('header_row')
                            ->label(self::text('fields.header_row'))
                            ->options(static fn (Get $get): array => self::rows(self::outlineIn($get)))
                            ->visible(self::isSheet(...))
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(static function (Get $get, Set $set): void {
                                $columns = $get('header_row');
                                self::fillColumns(is_scalar($columns) ? self::proposalIn($get, (int) $columns) : null, $set);
                            })
                            ->required(),
                        Grid::make(['default' => 1, 'sm' => 2])
                            ->visible(self::isSheet(...))
                            ->schema(array_map(self::column(...), StatementColumn::cases())),
                    ])
                    ->afterValidation(static fn (Set $set): mixed => $set('others', [])),

                Step::make('preview')
                    ->label(self::text('steps.preview'))
                    ->schema([
                        View::make($view)
                            ->viewData(static function (Get $get): array {
                                ['preview' => $preview, 'error' => $error] = self::previewOf(self::stateIn($get));

                                return ['preview' => $preview instanceof StatementPreviewDTO ? StatementTexts::preview($preview) : null, 'error' => $error];
                            }),
                        CheckboxList::make('others')
                            ->label(self::text('fields.others'))
                            ->helperText(self::text('helpers.others'))
                            ->options(static fn (Get $get): array => self::unsure($get))
                            ->visible(static fn (Get $get): bool => self::unsure($get) !== [])
                            ->live(),
                    ]),
            ])
            ->action(static function (Action $action, array $data): void {
                self::import($action, $data);
            });
    }

    /**
     * Deletes the upload of the dialog, with the file Livewire keeps beside it, if it is this one
     */
    public static function forgetUpload(Component $page): void
    {
        foreach (property_exists($page, 'mountedActions') && is_array($page->mountedActions) ? $page->mountedActions : [] as $mounted) {
            if (is_array($mounted) && ($mounted['name'] ?? null) === self::NAME) {
                $file = self::upload($mounted['data']['file'] ?? null);
                $file?->delete();

                if ($file instanceof TemporaryUploadedFile) {
                    FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path($file->getFilename().'.json', false));
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function import(Action $action, array $data): void
    {
        try {
            $file = self::isAllowed() ? self::fileOf($data) : null;

            if (! $file instanceof StatementFileDTO) {
                // The fields refuse it first; what slips past them is still no error page
                EntryActions::tell(TreasuryTexts::text('validation.not_saved'));

                return;
            }

            $done = app(StatementImportServiceInterface::class)->import($file, EntryActions::actor());
        } catch (Throwable $failure) {
            EntryActions::tell(StatementTexts::failure($failure) ?? throw $failure);

            return;
        }

        Notification::make()
            ->success()
            ->title(StatementTexts::choice('import.done', $done->new))
            ->body($done->matched === 0 ? null : StatementTexts::choice('import.matched', $done->matched))
            ->send();
        $action->success();
    }

    /**
     * What a step shows of the file, or why it cannot be read
     *
     * @return array{outline: StatementOutlineDTO|null, error: string|null}
     */
    private static function outlineOf(mixed $accountId, mixed $file): array
    {
        $path = self::upload($file)?->getRealPath();

        // A dialog is drawn without asking whether it may be opened: nothing of a file is told without the permission
        if (! is_string($accountId) || ! is_string($path) || ! self::isAllowed()) {
            return ['outline' => null, 'error' => null];
        }

        return once(static function () use ($accountId, $path): array {
            try {
                $imports = app(StatementImportServiceInterface::class);
                $refusal = $imports->refusal($accountId);

                return $refusal instanceof StatementRefusal
                    ? ['outline' => null, 'error' => StatementTexts::refusal($refusal)]
                    : ['outline' => $imports->outline(new StatementFileDTO($accountId, $path)), 'error' => null];
            } catch (Throwable $failure) {
                return ['outline' => null, 'error' => StatementTexts::failure($failure) ?? throw $failure];
            }
        });
    }

    private static function outlineIn(Get $get): ?StatementOutlineDTO
    {
        return self::outlineOf($get('account_id'), $get('file'))['outline'];
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return array{preview: StatementPreviewDTO|null, error: string|null}
     */
    private static function previewOf(array $state): array
    {
        try {
            $file = self::isAllowed() ? self::fileOf($state) : null;

            return ['preview' => $file instanceof StatementFileDTO ? self::preview($file) : null, 'error' => null];
        } catch (Throwable $failure) {
            return ['preview' => null, 'error' => StatementTexts::failure($failure) ?? throw $failure];
        }
    }

    /**
     * Asked by what is told and by the choice beside it, in one request
     */
    private static function preview(StatementFileDTO $file): StatementPreviewDTO
    {
        [$accountId, $path, $columns, $fileAccount, $others] = [$file->accountId, $file->path, $file->columns?->toArray(), $file->fileAccount, $file->others];

        return once(static fn (): StatementPreviewDTO => app(StatementImportServiceInterface::class)->preview(
            new StatementFileDTO($accountId, $path, $columns === null ? null : StatementColumns::fromArray($columns), $fileAccount, $others),
        ));
    }

    /**
     * @param  array<array-key, mixed>  $state
     *
     * @throws InvalidArgumentException when the columns chosen say no amount
     */
    private static function fileOf(array $state): ?StatementFileDTO
    {
        $accountId = $state['account_id'] ?? null;
        $path = self::upload($state['file'] ?? null)?->getRealPath();
        $outline = self::outlineOf($accountId, $state['file'] ?? null)['outline'];

        return is_string($accountId) && is_string($path) ? new StatementFileDTO(
            accountId: $accountId,
            path: $path,
            columns: $outline?->isSheet() === true ? StatementColumns::fromArray($state) : null,
            fileAccount: is_numeric($state['file_account'] ?? null) && ($state['is_this_account'] ?? false) === true ? (int) $state['file_account'] : null,
            others: array_values(array_map(intval(...), array_filter((array) ($state['others'] ?? []), is_numeric(...)))),
        ) : null;
    }

    /**
     * What the fields hold, from any of them
     *
     * @return array<string, mixed>
     */
    private static function stateIn(Get $get): array
    {
        $names = ['account_id', 'file', 'file_account', 'is_this_account', 'others', ...array_column(StatementColumn::cases(), 'value')];

        return array_combine($names, array_map(static fn (string $name): mixed => $get($name), $names));
    }

    /**
     * The lines passed over that may be another movement
     *
     * @return array<int, string>
     */
    private static function unsure(Get $get): array
    {
        $options = [];

        foreach (self::previewOf([...self::stateIn($get), 'others' => []])['preview']->unsure ?? [] as $move) {
            $options[$move->row] = StatementTexts::move($move);
        }

        return $options;
    }

    private static function told(Get $get): string
    {
        $outline = self::outlineIn($get);

        return match (true) {
            ! $outline instanceof StatementOutlineDTO => '',
            ! $outline->isSheet() => $outline->fileAccounts === [] ? self::text('recognised', ['name' => self::accountName($get)]) : '',
            default => self::text($outline->areRemembered ? 'remembered' : 'choose'),
        };
    }

    private static function isSheet(Get $get): bool
    {
        return self::outlineIn($get)?->isSheet() === true;
    }

    private static function column(StatementColumn $column): Select
    {
        return Select::make($column->value)
            ->label(self::text('fields.'.$column->value))
            ->helperText(in_array($column, [StatementColumn::Day, StatementColumn::Text, StatementColumn::Amount], true) ? self::text('helpers.'.$column->value) : null)
            ->options(static fn (Get $get): array => self::headersIn($get))
            ->native(false)
            ->multiple($column === StatementColumn::Text)
            ->maxItems($column === StatementColumn::Text ? StatementColumns::MAX_TEXTS : null)
            ->required($column === StatementColumn::Day)
            // Which ones go together is said once, beside the day, which there always is
            ->rule(static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get, $column): void {
                if ($column !== StatementColumn::Day) {
                    return;
                }

                try {
                    StatementColumns::fromArray(self::stateIn($get));
                } catch (InvalidArgumentException) {
                    $fail(self::text('columns_invalid'));
                }
            });
    }

    /**
     * @return array<string, string>
     */
    private static function headersIn(Get $get): array
    {
        $row = $get('header_row');
        $headers = array_filter(self::outlineIn($get)->headers[is_scalar($row) ? (int) $row : 0] ?? [], static fn (string $header): bool => $header !== '');

        return array_combine($headers, $headers);
    }

    /**
     * @return array<int, string>
     */
    private static function rows(?StatementOutlineDTO $outline): array
    {
        $rows = [];

        foreach ($outline->headers ?? [] as $number => $texts) {
            $rows[$number] = self::text('row', ['row' => (string) $number, 'texts' => Str::limit(implode(' · ', array_filter($texts, static fn (string $text): bool => $text !== '')), self::ROW_LENGTH, '…')]);
        }

        return $rows;
    }

    private static function proposalIn(Get $get, int $row): ?StatementColumns
    {
        $accountId = $get('account_id');
        $path = self::upload($get('file'))?->getRealPath();

        return is_string($accountId) && is_string($path) && self::isAllowed()
            ? app(StatementImportServiceInterface::class)->proposal(new StatementFileDTO($accountId, $path), $row)
            : null;
    }

    private static function fillColumns(?StatementColumns $columns, Set $set): void
    {
        foreach (StatementColumn::cases() as $column) {
            $set($column->value, $column === StatementColumn::Text ? $columns?->texts() ?? [] : $columns?->of($column));
        }
    }

    /**
     * The accounts of a bank in use, but for the one of payments not looked at yet
     *
     * @return array<string, string>
     */
    private static function accounts(): array
    {
        $unclassified = app(TreasurySettingsInterface::class)->current()->unclassifiedAccountId;

        /** @var array<string, string> $accounts */
        $accounts = TreasuryAccountModel::query()
            ->where('type', AccountType::Bank->value)
            ->where('is_active', true)
            ->when($unclassified !== null, static fn ($query) => $query->whereKeyNot($unclassified))
            ->orderBy('sort')
            ->pluck('name', 'id')
            ->all();

        return $accounts;
    }

    private static function accountName(Get $get): string
    {
        $id = $get('account_id');

        return is_string($id) ? self::accounts()[$id] ?? '' : '';
    }

    /**
     * The file of the field: Filament keeps a list of one, and a rule gets the file
     */
    private static function upload(mixed $state): ?TemporaryUploadedFile
    {
        $file = is_array($state) ? array_first($state) : $state;

        return $file instanceof TemporaryUploadedFile ? $file : null;
    }

    private static function isAllowed(): bool
    {
        return Gate::allows('create', TreasuryStatementImportModel::class);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return StatementTexts::text('import.'.$key, $replace);
    }
}
