<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A voucher may have its file, in the core's private store, beside its link or instead of it: where
 * it is, what it is and its size, never the name it came with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->string('url', 2048)->nullable()->change();
            $table->string('file_path', 191)->nullable()->unique();
            $table->string('file_kind', 10)->nullable();
            $table->unsignedInteger('file_bytes')->nullable();
        });
    }

    /**
     * Refused by the database while any voucher has only its file, which would be left without anything
     */
    public function down(): void
    {
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->string('url', 2048)->nullable(false)->change();
        });
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->dropUnique(['file_path']);
        });
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->dropColumn(['file_path', 'file_kind', 'file_bytes']);
        });
    }
};
