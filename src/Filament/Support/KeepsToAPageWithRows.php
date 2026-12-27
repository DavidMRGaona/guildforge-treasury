<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Component;

/**
 * For every list of the module: once the last row of its last page goes, Filament stays in that page
 * and says that there is nothing, with rows in the others. This goes to the last page that has some,
 * whatever took the row away: its own actions, those of several rows, or somebody else.
 *
 * @phpstan-require-extends Component
 *
 * @phpstan-require-implements HasTable
 */
trait KeepsToAPageWithRows
{
    /**
     * Called by Livewire before it draws the page, once everything asked of it is done
     */
    #[Unexposed]
    public function renderingKeepsToAPageWithRows(): void
    {
        // Only a dialog is drawn, and the list stays as it is
        if ($this->shouldSkipRender()) {
            return;
        }

        $records = $this->getTableRecords();

        if ($records instanceof LengthAwarePaginator && $records->currentPage() > $records->lastPage()) {
            $this->setPage($records->lastPage());
            $this->flushCachedTableRecords();
        }
    }
}
