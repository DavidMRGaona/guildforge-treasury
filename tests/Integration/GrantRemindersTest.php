<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Console\Commands\RemindGrantDeadlines;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Notifications\GrantDeadlineNotification;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\TreasuryServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The deadlines to justify the grants, told 30 and 7 days before to whoever manages the treasury
 */
final class GrantRemindersTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private UserModel $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-01 10:00:00');
        $this->registerOnAdminPanel([TreasuryGrantResource::class]);
        $this->app->make(Kernel::class)->registerCommand($this->app->make(RemindGrantDeadlines::class));
        $this->manager = $this->userWith(TreasuryPermissions::MANAGE);
    }

    /**
     * @param  list<string>  $runs
     * @param  list<string>  $sentOn
     */
    #[DataProvider('deadlines')]
    public function test_it_goes_out_once_for_each_of_both(string $justifyBy, array $runs, array $sentOn): void
    {
        $this->aGrantUntil($justifyBy);

        $sent = [];
        foreach ($runs as $day) {
            $this->travelTo($day.' 08:00:00');
            Notification::fake();
            // However often it runs that day
            $this->remind();
            $this->remind();
            if (Notification::sent($this->manager, GrantDeadlineNotification::class)->count() === 1) {
                $sent[] = $day;
            }
        }

        $this->assertSame($sentOn, $sent);
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function deadlines(): array
    {
        return [
            'every day' => ['2026-07-01', ['2026-05-31', '2026-06-01', '2026-06-02', '2026-06-23', '2026-06-24', '2026-06-25', '2026-07-01', '2026-07-02'], ['2026-06-01', '2026-06-24']],
            'days it did not run' => ['2026-07-01', ['2026-06-05', '2026-06-28', '2026-06-29'], ['2026-06-05', '2026-06-28']],
            'only at the end' => ['2026-07-01', ['2026-06-30', '2026-07-01'], ['2026-06-30']],
            'on its last day' => ['2026-07-01', ['2026-07-01'], ['2026-07-01']],
            'over already' => ['2026-07-01', ['2026-07-02'], []],
        ];
    }

    public function test_a_deadline_put_off_is_told_again(): void
    {
        $grant = $this->aGrantUntil('2026-06-05');
        $this->remind();
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['justifyBy' => new DateTimeImmutable('2026-06-25')]));

        Notification::fake();
        $this->remind();
        Notification::assertSentTo($this->manager, GrantDeadlineNotification::class, static fn (GrantDeadlineNotification $notice): bool => $notice->justifyBy === '2026-06-25');
    }

    public function test_back_to_a_deadline_or_open_again_it_is_told_again(): void
    {
        $grant = $this->aGrantUntil('2026-06-05');
        $change = fn (string $day, GrantStatus $status = GrantStatus::Granted): Grant => $this->editGrant($grant->id, $this->grantData($grant->activityId, $status, ['justifyBy' => new DateTimeImmutable($day)]));
        $this->remind();

        foreach ([fn (): Grant => $change('2026-06-25'), fn (): Grant => $change('2026-06-05', GrantStatus::Justified)] as $away) {
            $away();
            $change('2026-06-05');
            Notification::fake();
            $this->remind();
            Notification::assertSentToTimes($this->manager, GrantDeadlineNotification::class, 1);
        }
    }

    public function test_one_that_waited_until_its_deadline_was_over_is_not_told(): void
    {
        $grant = $this->aGrantUntil('2026-06-08');
        $notice = new GrantDeadlineNotification($grant->id, '2026-06-08');

        $this->travelTo('2026-06-08 20:00:00');
        $this->assertTrue($notice->shouldSend($this->manager, 'mail'));
        $this->travelTo('2026-06-09 08:00:00');
        $this->assertFalse($notice->shouldSend($this->manager, 'mail'));
    }

    public function test_only_what_is_granted_is_told_and_only_to_whoever_manages_it(): void
    {
        Notification::fake();
        $sees = $this->userWith(TreasuryPermissions::VIEW_ANY, TreasuryPermissions::CLOSE);
        foreach ([GrantStatus::Requested, GrantStatus::Justified, GrantStatus::Closed, GrantStatus::Rejected] as $status) {
            $this->aGrantUntil('2026-06-05', $status);
        }
        $this->aGrant();
        $this->remind();
        Notification::assertNothingSent();

        $this->aGrantUntil('2026-06-05');
        $this->remind();
        Notification::assertSentToTimes($this->manager, GrantDeadlineNotification::class, 1);
        Notification::assertNotSentTo($sees, GrantDeadlineNotification::class);
    }

    public function test_one_that_cannot_be_sent_leaves_the_others_and_is_tried_again(): void
    {
        $this->aGrantUntil('2026-06-04');
        $this->aGrantUntil('2026-06-05');
        $isFirst = true;
        $this->app->make(Dispatcher::class)->listen(NotificationSending::class, static function () use (&$isFirst): void {
            if ($isFirst) {
                $isFirst = false;

                throw new RuntimeException('No mail today');
            }
        });

        $this->remind(Command::FAILURE);
        $this->assertDatabaseCount('treasury_grant_reminders', 1);

        $this->remind();
        $this->assertDatabaseCount('treasury_grant_reminders', 2);
    }

    public function test_the_mail_says_which_one_and_until_when(): void
    {
        $grant = $this->aGrantUntil('2026-06-08', reference: 'Ayudas *2026* [aquí](https://example.com)');
        $notice = new GrantDeadlineNotification($grant->id, '2026-06-08');

        $mail = $notice->toMail($this->manager);
        $this->assertSame('Quedan 7 días para justificar una subvención', $mail->subject);
        $html = (string) app(Markdown::class)->render($mail->markdown ?? 'notifications::email', $mail->data());
        $this->assertStringContainsString('Ayudas *2026* [aquí](https://example.com)', html_entity_decode(strip_tags($html)));
        $this->assertStringNotContainsString('href="https://example.com"', $html);
        $this->assertStringContainsString('Quedan 7 días: el plazo de justificación acaba el 08/06/2026.', $html);
        $this->assertStringEndsWith('/admin/subvenciones-de-tesoreria/'.$grant->id, (string) $mail->actionUrl);

        $site = $notice->toSiteNotification($this->manager);
        $this->assertSame(['/admin/subvenciones-de-tesoreria/'.$grant->id, []], [$site->url, $site->namedPeople]);
        $this->assertSame([TreasuryServiceProvider::MAIL_GRANTS, 'treasury.grant', $grant->id], [$notice->mailCategory(), $notice->mailSubject()?->type, $notice->mailSubject()?->id]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function lastDays(): array
    {
        return ['a day before' => ['2026-06-07', 'Queda un día para justificar una subvención'], 'the last one' => ['2026-06-08', 'Hoy acaba el plazo para justificar una subvención']];
    }

    #[DataProvider('lastDays')]
    public function test_the_days_left_are_those_when_it_is_delivered(string $today, string $title): void
    {
        $grant = $this->aGrantUntil('2026-06-08');
        $this->travelTo($today.' 10:00:00');

        $this->assertSame($title, (new GrantDeadlineNotification($grant->id, '2026-06-08'))->toSiteNotification($this->manager)->title);
    }

    public function test_one_justified_while_it_waits_in_the_queue_is_not_told(): void
    {
        $grant = $this->aGrantUntil('2026-06-08');
        $notice = new GrantDeadlineNotification($grant->id, '2026-06-08');
        $this->assertTrue($notice->shouldSend($this->manager, 'mail'));
        $this->assertFalse((new GrantDeadlineNotification($grant->id, '2026-06-07'))->shouldSend($this->manager, 'mail'));

        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Justified, ['justifyBy' => new DateTimeImmutable('2026-06-08')]));
        $this->assertFalse($notice->shouldSend($this->manager, 'mail'));

        app(GrantServiceInterface::class)->delete($grant->id, null);
        $this->assertFalse($notice->shouldSend($this->manager, 'mail'));
        $this->assertNull($notice->mailSubject());
    }

    public function test_once_it_is_justified_nobody_is_asked_again(): void
    {
        $grant = $this->aGrantUntil('2026-06-08');
        $this->remind();
        $this->assertSame([1, 0], $this->bell());

        // Another change leaves the notice waiting
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['justifyBy' => new DateTimeImmutable('2026-06-08'), 'notes' => 'Nota']));
        $this->assertSame([1, 0], $this->bell());

        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Justified, ['justifyBy' => new DateTimeImmutable('2026-06-08')]));
        $this->assertSame([1, 1], $this->bell());

        app(GrantServiceInterface::class)->delete($grant->id, null);
        $this->assertSame([0, 0], $this->bell());
        $this->assertDatabaseCount('treasury_grant_reminders', 0);
    }

    public function test_whoever_manages_the_treasury_chooses_whether_to_get_them(): void
    {
        $category = $this->category();

        $this->assertSame([TreasuryServiceProvider::MAIL_GRANTS, true, true], [$category->key, $category->site, $category->mail]);
        $audience = $category->audience ?? $this->fail('It is offered to everybody');
        $this->assertTrue($audience($this->manager));
        $this->assertFalse($audience($this->userWith(TreasuryPermissions::VIEW_ANY)));
        foreach (['treasury::messages.title', $category->label, $category->description] as $text) {
            $this->assertTrue(app('translator')->has($text), $text);
        }
    }

    public function test_it_runs_every_day(): void
    {
        $tasks = array_filter(app(Schedule::class)->events(), static fn (Event $task): bool => str_contains((string) $task->command, 'treasury:remind-grants'));

        $this->assertEquals([['30 7 * * *', app(TimezoneServiceInterface::class)->displayTimezone()]], array_values(array_map(static fn (Event $task): array => [$task->expression, $task->timezone], $tasks)));
        // Beside the pass of the payments of other modules
        $this->assertCount(1, array_filter(app(Schedule::class)->events(), static fn (Event $task): bool => $task->description === 'treasury:payments'));
    }

    private function category(): MailCategoryDTO
    {
        return (new TreasuryServiceProvider($this->app))->registerMailCategories()[0];
    }

    private function aGrantUntil(string $justifyBy, GrantStatus $status = GrantStatus::Granted, string $reference = '2026/14'): Grant
    {
        return app(GrantServiceInterface::class)->create($this->grantData($this->anActivity('Jornadas '.uniqid())->id, $status, ['reference' => $reference, 'justifyBy' => new DateTimeImmutable($justifyBy)]), null);
    }

    private function remind(int $exitCode = Command::SUCCESS): void
    {
        $this->assertSame($exitCode, Artisan::call('treasury:remind-grants'));
    }

    /**
     * @return array{int, int} notices there are for the manager, and how many of them read
     */
    private function bell(): array
    {
        $notices = DB::table('site_notifications')->where('user_id', $this->manager->id);

        return [$notices->count(), $notices->clone()->whereNotNull('read_at')->count()];
    }
}
