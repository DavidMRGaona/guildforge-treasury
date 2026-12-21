<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the money is for («partidas»). For now only those of equity (loans, deposits and money held
 * for others), which the opening of the first fiscal year creates; `equity_kind` says which.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 80)->unique();
            $table->string('type', 20);
            $table->string('equity_kind', 20)->nullable();
            $table->timestamps();

            $table->index('type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_categories');
    }
};
