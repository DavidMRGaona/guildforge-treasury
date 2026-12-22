<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;

/**
 * Every notice the panel has given. Filament's own assertions look for one and forget the rest.
 */
trait ReadsNotices
{
    /**
     * Their titles; each is told once
     *
     * @return list<string>
     */
    protected function notices(): array
    {
        app(NotificationMailbox::class)->flush();
        $panel = new Notifications;
        $panel->mount();
        $panel->pullNotifications();

        return array_values($panel->notifications->map(static fn (Notification $notice): string => (string) $notice->getTitle())->all());
    }
}
