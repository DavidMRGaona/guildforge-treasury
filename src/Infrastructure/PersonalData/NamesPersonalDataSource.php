<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Domain\ValueObjects\SearchedName;

/**
 * The texts of the treasury that may name somebody (treasury#13): concepts, notes, vouchers, the
 * history and the copies of the closed years. Nothing says whose a name is, so what is found by the
 * whole name of the account or by its address is neither handed over nor touched: it is told to be
 * looked at, and somebody decides in «Quitar un nombre». A name of one word is of too many people to
 * look for.
 */
final readonly class NamesPersonalDataSource implements PersonalDataSourceInterface
{
    public const string KEY = 'treasury.names';

    private const string TEXTS = 'treasury::personal_data.names.';

    public function __construct(
        private NameSearchInterface $search,
        private TimezoneServiceInterface $timezones,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __(self::TEXTS.'label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(__(self::TEXTS.'category'), __(self::TEXTS.'purpose'), PersonalDataLegalBasis::LegalObligation)];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $places = $this->placesOf($subject);

        if ($places === null) {
            return PersonalDataExportDTO::nothing();
        }

        $notice = (string) __(self::TEXTS.'copy');

        return PersonalDataExportDTO::needsReview($notice, new PersonalDataRecordDTO(__(self::TEXTS.'record'), [
            (string) __(self::TEXTS.'where') => $places,
            (string) __(self::TEXTS.'notice') => $notice,
        ]));
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $places = $this->placesOf($subject);

        return $places === null
            ? PersonalDataErasureDTO::erased()
            // The month there is to answer whoever asks (art. 12.3 GDPR)
            : PersonalDataErasureDTO::needsReview(CarbonImmutable::instance($this->timezones->today())->addMonthNoOverflow(), __(self::TEXTS.'erasure', ['places' => $places]));
    }

    /**
     * «entradas del libro (2), historial de cambios (3)»; null when nothing is found
     */
    private function placesOf(PersonalDataSubject $subject): ?string
    {
        $counts = array_count_values(array_map(static fn (NameMatchDTO $match): string => $match->place->area(), $this->search->find($this->namesOf($subject))));

        return $counts === [] ? null : implode(', ', array_map(
            static fn (string $area, int $count): string => (string) __(self::TEXTS.'place', ['area' => __('treasury::personal_data.areas.'.$area), 'count' => $count]),
            array_keys($counts),
            $counts,
        ));
    }

    /**
     * @return list<SearchedName>
     */
    private function namesOf(PersonalDataSubject $subject): array
    {
        $account = $subject->isAccount() ? UserModel::query()->withTrashed()->find($subject->userId()) : null;
        $written = $account instanceof UserModel && $account->anonymized_at === null ? [(string) $account->display_name, (string) $account->name] : [];
        $names = [];

        foreach (array_unique([...array_filter($written, SearchedName::isWhole(...)), (string) $subject->email()]) as $name) {
            try {
                $names[] = SearchedName::fromString($name);
            } catch (InvalidArgumentException) {
                // Too short or too long to be looked for
            }
        }

        return $names;
    }
}
