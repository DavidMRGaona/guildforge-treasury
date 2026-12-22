<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What proves each entry. The module's service deletes them with their entry, after writing them
 * down in its history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_vouchers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('entry_id')->constrained('treasury_entries')->restrictOnDelete();
            $table->string('url', 2048);
            $table->string('document_number', 60)->nullable();
            $table->date('issued_on')->nullable();
            $table->string('issuer_tax_id', 20)->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['entry_id', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_vouchers');
    }
};
