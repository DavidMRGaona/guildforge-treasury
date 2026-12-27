<?php

declare(strict_types=1);

namespace Modules\Treasury\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Panel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\VoucherArchiveFileDTO;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Filament\Support\VoucherArchiveAction;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hands over the ZIP with the vouchers of a grant. Whoever may not export its account in the panel gets
 * the 404 of a grant that is not there, asked before anything is looked for.
 */
final class VoucherArchiveController extends Controller
{
    private const int CHUNK_BYTES = 65536;

    public function __invoke(Request $request, string $grant, VoucherArchivesInterface $archives): Response
    {
        $user = $request->user();
        $panel = Filament::getPanel('admin');
        abort_unless($user instanceof UserModel && $panel instanceof Panel && $user->canAccessPanel($panel) && Gate::forUser($user)->allows('exportAny', TreasuryGrantModel::class), 404);
        // PostgreSQL refuses a malformed uuid instead of finding nothing
        abort_unless(Str::isUuid($grant), 404);

        try {
            $file = $archives->open($grant, (string) $user->id);
        } catch (GrantNotFoundException) {
            abort(404);
        }

        if (! $file instanceof VoucherArchiveFileDTO) {
            Notification::make()->warning()->title(TreasuryTexts::text('grants.vouchers.gone'))->body(TreasuryTexts::text('grants.vouchers.gone_body'))->send();

            return redirect(TreasuryGrantResource::getUrl('view', ['record' => $grant, 'action' => VoucherArchiveAction::NAME], panel: 'admin'));
        }

        return $this->stream($file);
    }

    private function stream(VoucherArchiveFileDTO $file): StreamedResponse
    {
        $name = Str::limit(Str::slug(TreasuryTexts::text('grants.vouchers.file_name', ['grant' => $file->grant])), 100, '').'.zip';
        $stream = $file->stream;

        return new StreamedResponse(static function () use ($stream): void {
            while (! feof($stream)) {
                echo fread($stream, self::CHUNK_BYTES);
                flush();
            }

            fclose($stream);
        }, Response::HTTP_OK, [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) $file->bytes,
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
