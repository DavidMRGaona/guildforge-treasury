<?php

declare(strict_types=1);

use App\Http\Middleware\KeepOutOfSearchEngines;
use App\Http\Middleware\ThrottleWhereListed;
use Illuminate\Support\Facades\Route;
use Modules\Treasury\Http\Controllers\VoucherArchiveController;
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

// The ZIP with the vouchers of a grant, for whoever may export its account. The same of its id
Route::get('admin/tesoreria/subvenciones/{grant}/justificantes', VoucherArchiveController::class)
    ->middleware([
        'auth',
        KeepOutOfSearchEngines::class,
        ThrottleWhereListed::class.':'.TreasuryServiceProvider::VOUCHERS_LIMITER,
    ])
    ->name('treasury.grants.vouchers');
