<?php

declare(strict_types=1);

namespace Modules\Treasury\Notifications;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Notifications\Support\LiteralMailLine;
use DateTimeImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\TreasuryServiceProvider;

/**
 * The deadline to justify a grant is near. It carries ids only: the grant is read again when it is
 * delivered, and nothing is sent once it is justified, its deadline is another or it is not there.
 */
final class GrantDeadlineNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use Queueable;

    public const string SUBJECT_TYPE = 'treasury.grant';

    /**
     * @param  string  $justifyBy  Y-m-d, the deadline it is about
     */
    public function __construct(
        public readonly string $grantId,
        public readonly string $justifyBy,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        // One that waited until the deadline was over reminds of nothing
        return $this->justifyBy >= app(TimezoneServiceInterface::class)->today()->format('Y-m-d') && $this->grant() instanceof TreasuryGrantModel;
    }

    public function mailCategory(): string
    {
        return TreasuryServiceProvider::MAIL_GRANTS;
    }

    public function mailSubject(): ?MailSubjectDTO
    {
        $grant = $this->grant();

        return $grant instanceof TreasuryGrantModel
            ? new MailSubjectDTO(self::SUBJECT_TYPE, $grant->id, $grant->label(), 'treasury::messages.grants.reminders.grant')
            : null;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->said('title'))
            ->line(LiteralMailLine::labelled($this->text('grant'), (string) $this->grant()?->label()))
            ->line($this->said('line'))
            ->line($this->text('paid'))
            ->action($this->text('action'), url($this->path()));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: $this->said('title'),
            url: $this->path(),
            body: $this->text('body', ['grant' => (string) $this->grant()?->label(), 'day' => $this->day()]),
            icon: 'calendar-days',
        );
    }

    /**
     * The one it is about, while it is still to be justified by that day
     */
    private function grant(): ?TreasuryGrantModel
    {
        $grant = TreasuryGrantModel::query()->find($this->grantId);

        return $grant instanceof TreasuryGrantModel && $grant->status === GrantStatus::Granted->value && $grant->justify_by?->format('Y-m-d') === $this->justifyBy
            ? $grant
            : null;
    }

    /**
     * With the days left when it is delivered
     */
    private function said(string $key): string
    {
        $today = new DateTimeImmutable(app(TimezoneServiceInterface::class)->today()->format('Y-m-d'));
        $until = $today->diff(new DateTimeImmutable($this->justifyBy));
        $left = $until->invert === 1 ? 0 : (int) $until->days;

        return trans_choice('treasury::messages.grants.reminders.'.$key, $left, ['count' => $left, 'day' => $this->day()]);
    }

    private function day(): string
    {
        return implode('/', array_reverse(explode('-', $this->justifyBy)));
    }

    private function path(): string
    {
        return TreasuryGrantResource::getUrl('view', ['record' => $this->grantId], isAbsolute: false, panel: 'admin');
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function text(string $key, array $replace = []): string
    {
        return (string) __('treasury::messages.grants.reminders.'.$key, $replace);
    }
}
