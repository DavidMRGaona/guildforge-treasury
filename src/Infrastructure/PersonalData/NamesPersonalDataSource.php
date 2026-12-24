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
        if (! $this->isNamed($subject)) {
            return PersonalDataExportDTO::nothing();
        }

        $notice = (string) __(self::TEXTS.'copy');

        return PersonalDataExportDTO::needsReview($notice, new PersonalDataRecordDTO(__(self::TEXTS.'record'), [(string) __(self::TEXTS.'notice') => $notice]));
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        return $this->isNamed($subject)
            // The month there is to answer whoever asks (art. 12.3 GDPR)
            ? PersonalDataErasureDTO::needsReview(CarbonImmutable::instance($this->timezones->today())->addMonthNoOverflow(), __(self::TEXTS.'erasure'))
            : PersonalDataErasureDTO::erased();
    }

    /**
     * Neither where nor how many times: everybody chooses the name of their account, and the answer
     * would tell what the treasury says of anybody else. Whoever looks at it sees it all.
     */
    private function isNamed(PersonalDataSubject $subject): bool
    {
        return $this->search->find($this->namesOf($subject)) !== [];
    }

    /**
     * One that cannot be looked for fails the whole call: never as if there was nothing
     *
     * @return list<SearchedName>
     */
    private function namesOf(PersonalDataSubject $subject): array
    {
        $account = $subject->isAccount() ? UserModel::query()->withTrashed()->find($subject->userId()) : null;
        $names = $account instanceof UserModel && $account->anonymized_at === null
            ? array_filter([(string) $account->display_name, (string) $account->name], SearchedName::isWhole(...))
            : [];

        if ($subject->email() !== null) {
            $names[] = $subject->email();
        }

        return array_map(SearchedName::fromString(...), array_values(array_unique($names)));
    }
}
