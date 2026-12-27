<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * The ZIPs with the vouchers of a grant that wait to be downloaded, one at most for each grant. The
 * files are in a private folder of the server, and only for a few days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_voucher_archives', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('grant_id')->unique()->constrained('treasury_grants')->cascadeOnDelete();
            $table->string('status', 10);
            $table->string('file', 50)->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->json('unreadable')->nullable();
            $table->boolean('is_store_down')->default(false);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_voucher_archives');

        // Nobody would know of them any more, and they have data of people. The folder of VoucherArchiveFiles
        File::deleteDirectory(storage_path('app/treasury-voucher-archives'));
    }
};
