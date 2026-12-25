<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\DTOs\PaymentHistoryPageDTO;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A source whose first page is empty and still has another one, as one that left out what is on it;
 * that one has the only payment it holds
 */
final class PagedPaymentSource implements PaymentSourceInterface
{
    public const string TYPE = 'core.paged';

    public static ?PaymentDTO $payment = null;

    /** @var list<string|null> the cursors asked for */
    public static array $asked = [];

    /** The payment in the first page, and always another page after it */
    public static bool $neverEnds = false;

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return 'Cobros por páginas';
    }

    public function payment(string $paymentId): ?PaymentDTO
    {
        return self::$payment?->id === $paymentId ? self::$payment : null;
    }

    public function history(string $since, ?string $cursor, int $limit): PaymentHistoryPageDTO
    {
        self::$asked[] = $cursor;

        if (self::$neverEnds) {
            return new PaymentHistoryPageDTO($cursor === null && self::$payment instanceof PaymentDTO ? [self::$payment] : [], 'after-'.count(self::$asked));
        }

        return $cursor === null
            ? new PaymentHistoryPageDTO([], 'second')
            : new PaymentHistoryPageDTO(self::$payment instanceof PaymentDTO ? [self::$payment] : [], null);
    }

    public function describe(array $paymentIds, ?Authenticatable $viewer): array
    {
        return [];
    }
}
