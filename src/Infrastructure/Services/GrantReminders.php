<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\GrantRemindersInterface;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Notifications\GrantDeadlineNotification;
use Modules\Treasury\Notifications\VoucherArchiveNotification;
use Modules\Treasury\TreasuryServiceProvider;
use Throwable;

final readonly class GrantReminders implements GrantRemindersInterface
{
    public function __construct(
        private TimezoneServiceInterface $timezones,
        private PermissionHolderFinder $holders,
    ) {}

    public function send(): int
    {
        $today = new DateTimeImmutable($this->timezones->today()->format('Y-m-d'));
        $grants = TreasuryGrantModel::query()
            ->where('status', GrantStatus::Granted->value)
            ->whereDate('justify_by', '>=', $today->format('Y-m-d'))
            ->whereDate('justify_by', '<=', $today->modify('+'.max(self::DAYS).' days')->format('Y-m-d'))
            ->orderBy('justify_by')
            ->orderBy('id')
            ->get();
        $failed = 0;

        foreach ($grants as $grant) {
            // One that fails leaves the others to be reminded of
            try {
                $this->remind($grant, $today);
            } catch (Throwable $exception) {
                $failed++;
                Log::error('The deadline of a grant could not be reminded of', ['grant_id' => $grant->id, 'exception' => $exception::class]);
            }
        }

        return $failed;
    }

    public function settle(string $grantId): void
    {
        // Back to that deadline, or open again, it is reminded of again
        DB::table('treasury_grant_reminders')->where('grant_id', $grantId)->delete();
        $this->afterCommit($grantId, static function () use ($grantId): void {
            app(SiteNotificationServiceInterface::class)->resolveSubject(TreasuryServiceProvider::MAIL_GRANTS, GrantDeadlineNotification::SUBJECT_TYPE, $grantId);
        });
    }

    public function forget(string $grantId): void
    {
        $this->afterCommit($grantId, static function () use ($grantId): void {
            foreach ([GrantDeadlineNotification::SUBJECT_TYPE, VoucherArchiveNotification::SUBJECT_TYPE] as $type) {
                app(MailSubjectMuteServiceInterface::class)->forgetSubject($type, $grantId);
            }
        });
    }

    public function tellAgain(string $grantId): void
    {
        DB::table('treasury_grant_reminders')->where('grant_id', $grantId)->delete();
        $this->forget($grantId);
    }

    /**
     * Written down and sent together: when it cannot be sent, it is not written down either
     */
    private function remind(TreasuryGrantModel $grant, DateTimeImmutable $today): void
    {
        $deadline = (string) $grant->justify_by?->format('Y-m-d');
        $left = (int) $today->diff(new DateTimeImmutable($deadline))->days;
        $days = array_find(self::DAYS, static fn (int $days): bool => $left <= $days);

        DB::transaction(function () use ($grant, $deadline, $days): void {
            $isNew = DB::table('treasury_grant_reminders')->insertOrIgnore([
                'id' => Str::uuid7()->toString(),
                'grant_id' => $grant->id,
                'justify_by' => $deadline,
                'days_before' => $days,
                'created_at' => now(),
            ]) === 1;

            if ($isNew) {
                Notification::send($this->holders->usersWhoCan(TreasuryPermissions::MANAGE), new GrantDeadlineNotification($grant->id, $deadline));
            }
        });
    }

    /**
     * What became of the notices never costs the change that was made
     *
     * @param  Closure(): void  $do
     */
    private function afterCommit(string $grantId, Closure $do): void
    {
        DB::afterCommit(static function () use ($grantId, $do): void {
            try {
                $do();
            } catch (Throwable $exception) {
                Log::warning('The notices of a grant could not be settled', ['grant_id' => $grantId, 'exception' => $exception::class]);
            }
        });
    }
}
