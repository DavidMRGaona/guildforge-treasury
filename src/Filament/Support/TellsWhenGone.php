<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Support\Components\Attributes\Unexposed;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * For the pages of one record: when somebody deletes it while the page is open, whatever is done
 * next says so and leads to the list, instead of a «not found» over what was being written. An
 * address of something that is not there is still not found.
 *
 * @phpstan-require-extends Page
 */
trait TellsWhenGone
{
    private bool $isGone = false;

    /**
     * What is said, as a text of the module
     */
    abstract protected function goneText(): string;

    #[Unexposed]
    public function resolveScopedModelProperties(): void
    {
        try {
            parent::resolveScopedModelProperties();
        } catch (NotFoundHttpException $notFound) {
            if (! Livewire::isLivewireRequest()) {
                throw $notFound;
            }

            $this->leaveForTheList();
        }
    }

    /**
     * Nothing else of the request can be done without the record
     */
    public function exception(Throwable $e, callable $stopPropagation): void
    {
        if ($this->isGone) {
            $stopPropagation();
        }
    }

    private function leaveForTheList(): void
    {
        // Asked for more than once in a request
        if ($this->isGone) {
            return;
        }

        $this->isGone = true;
        // Its dialogs would still be drawn
        $this->mountedActions = [];
        Notification::make()->danger()->title(TreasuryTexts::text($this->goneText()))->persistent()->send();
        $this->skipRender();
        $this->redirect(static::getResource()::getUrl());
    }
}
