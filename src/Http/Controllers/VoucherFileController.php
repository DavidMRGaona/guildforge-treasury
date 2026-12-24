<?php

declare(strict_types=1);

namespace Modules\Treasury\Http\Controllers;

use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Http\Controllers\Controller;
use App\Http\Responses\PrivateFileResponder;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hands over the file of a voucher. Whoever does not see the ledger in the panel gets the 404 of one
 * that is not there, asked before anything is looked for.
 */
final class VoucherFileController extends Controller
{
    public function __invoke(Request $request, string $voucher, PrivateFileResponder $responder): Response
    {
        $user = $request->user();
        $panel = Filament::getPanel('admin');
        abort_unless($user instanceof UserModel && $panel instanceof Panel && $user->canAccessPanel($panel) && Gate::forUser($user)->allows('viewAny', TreasuryEntryModel::class), 404);

        // PostgreSQL refuses a malformed uuid instead of finding nothing
        $row = Str::isUuid($voucher) ? TreasuryVoucherModel::query()->with(['entry', 'payment'])->find($voucher) : null;
        $file = $row?->file();
        // While it waits with its payment there is no entry, and whoever sees the ledger sees both
        $of = $row->entry ?? $row?->payment;
        abort_unless($file instanceof VoucherFile && $of !== null && ($of instanceof TreasuryPaymentModel || Gate::forUser($user)->allows('view', $of)), 404);

        try {
            $day = $of instanceof TreasuryPaymentModel ? $of->paid_on : $of->occurred_on;

            return $responder->respond($file->path, $file->kind, $this->name((string) $day?->format('Y-m-d'), (string) $of->concept, (string) $row->document_number));
        } catch (PrivateFileRefusedException|PrivateFileUnavailableException $failure) {
            // Never its message, only what it was about
            Log::warning('The file of a treasury voucher could not be read from the private store', ['voucher_id' => $row->id, 'exception' => $failure::class]);

            return response()->view('treasury::filament.voucher-unavailable', [], Response::HTTP_SERVICE_UNAVAILABLE)
                ->header('Cache-Control', 'no-store, private');
        }
    }

    /**
     * The core cuts a long name at its end, where the number is: the concept gives way instead
     */
    private function name(string $day, string $concept, string $number): string
    {
        $room = PrivateFileRules::DOWNLOAD_NAME_LENGTH - mb_strlen(TreasuryTexts::text('vouchers.download', ['day' => $day, 'concept' => '', 'number' => $number]));

        return TreasuryTexts::text('vouchers.download', ['day' => $day, 'concept' => trim(mb_substr($concept, 0, $room)), 'number' => $number]);
    }
}
