<?php

declare(strict_types=1);

namespace Modules\Treasury\Notifications;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Domain\Enums\VoucherArchiveStatus;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\VoucherArchiveAction;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherArchiveModel;
use Modules\Treasury\TreasuryServiceProvider;

/**
 * What became of the ZIP somebody asked for, only in the bell. It carries ids only: how it is now is
 * read when it is delivered. Its subject is not the one of the deadlines: whoever muted those still
 * asked for this. Both are forgotten together (GrantReminders), since both say how the grant is called.
 */
final class VoucherArchiveNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use Queueable;

    public const string SUBJECT_TYPE = 'treasury.grant-vouchers';

    public function __construct(
        public readonly string $archiveId,
        public readonly string $grantId,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [HasSiteNotification::CHANNEL];
    }

    /**
     * Nothing to whoever may not download it any more
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $notifiable instanceof UserModel
            && Gate::forUser($notifiable)->allows('exportAny', TreasuryGrantModel::class)
            && in_array($this->archive()?->status, [VoucherArchiveStatus::Ready, VoucherArchiveStatus::Failed], true);
    }

    public function mailCategory(): string
    {
        return TreasuryServiceProvider::MAIL_VOUCHERS;
    }

    public function mailSubject(): ?MailSubjectDTO
    {
        $grant = $this->grant();

        return $grant instanceof TreasuryGrantModel
            ? new MailSubjectDTO(self::SUBJECT_TYPE, $grant->id, $grant->label(), 'treasury::messages.grants.vouchers.notices.grant')
            : null;
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        $archive = $this->archive();
        $grant = $this->grant();

        if (! $archive instanceof TreasuryVoucherArchiveModel || ! $grant instanceof TreasuryGrantModel) {
            return null;
        }

        $said = $archive->status === VoucherArchiveStatus::Ready ? 'ready' : 'failed';

        return new SiteNotificationDTO(
            title: $this->text($said),
            url: TreasuryGrantResource::getUrl('view', ['record' => $grant->id, 'action' => VoucherArchiveAction::NAME], isAbsolute: false, panel: 'admin'),
            body: $this->text($said.'_body', [
                'grant' => $grant->label(),
                'until' => $archive->expires_at === null ? '' : app(TimezoneServiceInterface::class)->format($archive->expires_at),
            ]),
            icon: 'file-text',
        );
    }

    private function archive(): ?TreasuryVoucherArchiveModel
    {
        return TreasuryVoucherArchiveModel::query()->find($this->archiveId);
    }

    private function grant(): ?TreasuryGrantModel
    {
        return TreasuryGrantModel::query()->find($this->grantId);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function text(string $key, array $replace = []): string
    {
        return (string) __('treasury::messages.grants.vouchers.notices.'.$key, $replace);
    }
}
