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
use Carbon\CarbonImmutable;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Domain\ValueObjects\SearchedName;

/**
 * The texts of the treasury that may name somebody (treasury#13): concepts, notes, vouchers, the
 * history and the copies of the closed years. Only the address of the person is looked for, since they
 * proved it is theirs. Everybody chooses their public name: an answer that depended on it would tell
 * anybody what the treasury says of others. So of names the same is told to everybody: to ask the
 * administration, who looks for them in «Quitar un nombre».
 *
 * Nothing says that a text with the address is about its owner alone, so what is found is neither
 * handed over nor touched: it is told to be looked at.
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
        if ($this->isNamed($subject)) {
            $notice = (string) __(self::TEXTS.'copy');

            return PersonalDataExportDTO::needsReview($notice, $this->record([(string) __(self::TEXTS.'notice') => $notice]));
        }

        // An address with no account gets nothing, as the contract asks: what describe() says is above it
        return $subject->isAccount()
            ? new PersonalDataExportDTO(['names' => (string) __(self::TEXTS.'by_name')], [$this->record([])])
            : PersonalDataExportDTO::nothing();
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        return $this->isNamed($subject)
            // The month there is to answer whoever asks (art. 12.3 GDPR)
            ? PersonalDataErasureDTO::needsReview(CarbonImmutable::instance($this->timezones->today())->addMonthNoOverflow(), __(self::TEXTS.'erasure'))
            : PersonalDataErasureDTO::erased();
    }

    /**
     * Neither where nor how many times: whoever looks at it sees it all
     */
    private function isNamed(PersonalDataSubject $subject): bool
    {
        return $subject->email() !== null && $this->search->find([SearchedName::address($subject->email())]) !== [];
    }

    /**
     * @param  array<string, string>  $fields  before what is told to everybody
     */
    private function record(array $fields): PersonalDataRecordDTO
    {
        return new PersonalDataRecordDTO(__(self::TEXTS.'record'), [...$fields, (string) __(self::TEXTS.'your_name') => (string) __(self::TEXTS.'by_name')]);
    }
}
