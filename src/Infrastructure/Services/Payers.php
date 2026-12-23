<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use App\Application\Payments\Services\PaymentReaderInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Treasury\Application\Services\PayersInterface;

final readonly class Payers implements PayersInterface
{
    public function __construct(private PaymentReaderInterface $reader) {}

    public function of(array $payments, ?Authenticatable $viewer): array
    {
        $described = [];

        foreach (array_unique(array_column($payments, 'type')) as $type) {
            $ofType = array_filter($payments, static fn (array $payment): bool => $payment['type'] === $type);
            $result = $this->reader->describe($type, array_values(array_unique(array_column($ofType, 'id'))), $viewer);

            foreach ($ofType as $key => $payment) {
                $description = $result->find($payment['id']);

                if ($description instanceof PaymentDescriptionDTO) {
                    $described[$key] = $description;
                }
            }
        }

        return $described;
    }
}
