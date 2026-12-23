<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Linking\DTOs\LinkableRecordDTO;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\RecordLink;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\EditTreasuryActivity;

/**
 * The form of an activity. What its fields refuse, the service refuses again.
 */
final class ActivityForm
{
    /**
     * @return list<Component>
     */
    public static function sections(): array
    {
        return [
            Section::make()
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('name')
                        ->label(self::text('fields.name'))
                        ->helperText(self::text('helpers.name'))
                        ->required()
                        ->maxLength(CatalogueName::MAX_LENGTH)
                        // `required` lets Unicode spaces through
                        ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (! is_string($value) || CatalogueName::normalise($value) === '') {
                                $fail(TreasuryTexts::text('validation.blank'));
                            }
                        })
                        ->columnSpanFull(),

                    DatePicker::make('starts_on')
                        ->label(self::text('fields.starts_on'))
                        ->helperText(self::text('helpers.days'))
                        ->native(false)
                        ->displayFormat('d/m/Y'),

                    DatePicker::make('ends_on')
                        ->label(self::text('fields.ends_on'))
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->rule(static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            $starts = $get('starts_on');

                            // Both as Y-m-d, with a time after it at most
                            if (is_string($starts) && is_string($value) && $starts !== '' && substr($value, 0, 10) < substr($starts, 0, 10)) {
                                $fail(self::text('validation.ends_before'));
                            }
                        }),

                    Textarea::make('description')
                        ->label(self::text('fields.description'))
                        ->helperText(self::text('helpers.description'))
                        ->rows(3)
                        ->maxLength(Activity::DESCRIPTION_MAX_LENGTH)
                        ->columnSpanFull(),
                ]),

            Section::make(LinkedRecords::text('title'))
                ->description(LinkedRecords::text('description'))
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Select::make('link_type')
                        ->label(LinkedRecords::text('type'))
                        ->options(static fn (object $livewire): array => LinkedRecords::types(self::linkRead($livewire)?->type))
                        ->placeholder(LinkedRecords::text('none'))
                        ->native(false)
                        ->live()
                        ->afterStateUpdated(static function (Set $set): void {
                            $set('link_id', null);
                        }),

                    Select::make('link_id')
                        ->label(LinkedRecords::text('record'))
                        ->options(static fn (Get $get): array => LinkedRecords::options($get('link_type')))
                        ->getSearchResultsUsing(static fn (string $search, Get $get): array => LinkedRecords::options($get('link_type'), $search))
                        ->getOptionLabelUsing(static fn (mixed $value, Get $get, object $livewire): ?string => self::linkLabel($get('link_type'), $value, self::linkRead($livewire)))
                        ->native(false)
                        ->searchable()
                        ->visible(static fn (Get $get): bool => is_string($get('link_type')) && $get('link_type') !== '')
                        ->required(),
                ]),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    public static function fill(Activity $activity): array
    {
        return [
            'name' => $activity->name->value,
            'description' => $activity->description,
            'starts_on' => $activity->startsOn?->format('Y-m-d'),
            'ends_on' => $activity->endsOn?->format('Y-m-d'),
            'link_type' => $activity->link?->type,
            'link_id' => $activity->link?->id,
        ];
    }

    /**
     * What the form holds, as the service takes it
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException when something in it is not valid
     */
    public static function read(array $data): ActivityDataDTO
    {
        $value = static fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;
        $type = $value('link_type');

        return new ActivityDataDTO(
            name: $value('name') ?? '',
            description: $value('description'),
            startsOn: VoucherFields::day($value('starts_on')),
            endsOn: VoucherFields::day($value('ends_on')),
            link: $type === null ? null : new RecordLink($type, $value('link_id') ?? ''),
        );
    }

    /**
     * The one it was linked to when the page was opened keeps a name though it cannot be seen, so the
     * rest can be saved
     */
    private static function linkLabel(mixed $type, mixed $id, ?RecordLink $had): ?string
    {
        $linked = LinkedRecords::find($type, $id);

        return match (true) {
            $linked instanceof LinkableRecordDTO => LinkedRecords::label($linked),
            $had instanceof RecordLink && $had->type === $type && $had->id === $id => LinkedRecords::text('unavailable'),
            default => null,
        };
    }

    private static function linkRead(object $livewire): ?RecordLink
    {
        return $livewire instanceof EditTreasuryActivity && $livewire->linkRead !== null ? RecordLink::fromText($livewire->linkRead) : null;
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('activities.'.$key);
    }
}
