<?php

declare(strict_types=1);

use App\Http\Middleware\KeepOutOfSearchEngines;
use App\Http\Middleware\ThrottleWhereListed;
use Illuminate\Support\Facades\Route;
use Modules\Treasury\Http\Controllers\VoucherFileController;
use Modules\Treasury\TreasuryServiceProvider;

// The file of a voucher, for whoever sees the ledger in the panel. No pattern on the id: a malformed
// one gets the same 404 as one that is not there
Route::get('admin/tesoreria/justificantes/{voucher}', VoucherFileController::class)
    ->middleware([
        'auth',
        KeepOutOfSearchEngines::class,
        ThrottleWhereListed::class.':'.TreasuryServiceProvider::VOUCHERS_LIMITER,
    ])
    ->name('treasury.vouchers.file');
