<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\DTOs\GrantFiguresDTO;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * The grants somebody gave the association, for the modules that show them, such as the transparency
 * portal: what they say of themselves and what the ledger says came in and was given back. Never the
 * notes, the report, the expenses nor the vouchers. Whoever shows one decides it and reads its texts
 * before, since they may name people.
 *
 * The core refuses the whole list for one grant that breaks its contract, so what the module admits
 * and the core does not is put right here.
 */
final readonly class TreasuryReceivedGrants implements ReceivedGrantsProviderInterface
{
    public function __construct(
        private GrantRepositoryInterface $grants,
        private GrantFiguresInterface $figures,
    ) {}

    public function receivedGrants(): array
    {
        // Justified and closed too: one that left the list would be taken for withdrawn
        $grants = $this->grants->awarded();
        $figures = $this->figures->ofEach(array_map(static fn (Grant $grant): string => $grant->id, $grants));

        return array_map(fn (Grant $grant): ReceivedGrantDTO => $this->received($grant, $figures[$grant->id]), $grants);
    }

    private function received(Grant $grant, GrantFiguresDTO $figures): ReceivedGrantDTO
    {
        return new ReceivedGrantDTO(
            id: $grant->id,
            grantor: $this->visible($grant->granter),
            reference: $this->visible($grant->reference),
            purpose: $grant->purpose,
            awardedOn: (string) $grant->grantedOn?->format('Y-m-d'),
            awardedCents: $grant->granted->cents ?? 0,
            receivedCents: $this->cents($figures->received, $grant->id),
            returnedCents: $this->cents($figures->repaid, $grant->id),
        );
    }

    /**
     * A text with nothing but invisible characters passes for one in the form
     */
    private function visible(string $text): string
    {
        return preg_match('/[^\s\p{Cc}\p{Cf}]/u', $text) === 1 ? $text : (string) __('treasury::messages.grants.unsaid');
    }

    /**
     * Never below zero: no entry undoes more than there was, so only rows changed by hand say so. It is
     * told as nothing, and left in the log for somebody to mend.
     */
    private function cents(Money $amount, string $grantId): int
    {
        if ($amount->isNegative()) {
            Log::warning('The ledger says less than nothing of a grant', ['grant_id' => $grantId]);
        }

        return max(0, $amount->cents);
    }
}
