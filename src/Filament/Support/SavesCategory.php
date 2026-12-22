<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Exceptions\CategoryNotFoundException;
use Modules\Treasury\Domain\Exceptions\CategoryRefusedException;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;

/**
 * What the pages that add and edit a category share: the service saves it, and what it refuses is
 * said beside the field to change
 */
trait SavesCategory
{
    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(CategoryDataDTO): Category  $save
     */
    protected function saveCategory(array $data, Closure $save): Category
    {
        $value = static fn (string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';

        try {
            return $save(new CategoryDataDTO(
                name: $value('name'),
                type: CategoryType::tryFrom($value('type')) ?? throw new InvalidArgumentException('Unknown type'),
                line: ModelLine::tryFrom($value('model_line')),
                equityKind: EquityKind::tryFrom($value('equity_kind')),
                isPrize: (bool) ($data['is_prize'] ?? false),
                isActive: (bool) ($data['is_active'] ?? true),
            ));
        } catch (CategoryRefusedException $refused) {
            $message = TreasuryCategoryResource::refusal($refused->reason);

            if ($refused->reason === CategoryRefusal::ChangedMeanwhile) {
                // About the whole page, not about any field
                Notification::make()->danger()->title($message)->persistent()->send();

                throw new Halt($refused->getMessage(), $refused->getCode(), $refused);
            }

            throw ValidationException::withMessages([$refused->reason === CategoryRefusal::NameTaken ? 'data.name' : 'data.type' => $message]);
        } catch (CategoryNotFoundException $gone) {
            // Deleted while this change waited for its turn
            Notification::make()->danger()->title(TreasuryTexts::text('categories.gone'))->persistent()->send();

            throw new Halt($gone->getMessage(), $gone->getCode(), $gone);
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            throw ValidationException::withMessages(['data.name' => TreasuryTexts::text('validation.not_saved')]);
        }
    }
}
