<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('santunan_coupon_settings', function (Blueprint $table): void {
            $table->id();
            $table->year('tahun_program')->unique();
            $table->json('configuration');
            $table->string('fingerprint', 64)->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
        });
        Schema::create('santunan_coupons', function (Blueprint $table): void {
            $table->id();
            $table->year('tahun_program');
            // Keep the issuance ledger even when a participation is deleted.
            $table->unsignedBigInteger('participation_id');
            $table->unsignedInteger('number');
            $table->string('source', 255);
            $table->string('region', 40)->nullable();
            $table->unsignedInteger('ordinal');
            $table->timestamp('issued_at');
            $table->unique(['tahun_program', 'number'], 'santunan_coupon_year_number_uq');
            $table->unique(['tahun_program', 'participation_id'], 'santunan_coupon_year_participation_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('santunan_coupons');
        Schema::dropIfExists('santunan_coupon_settings');
    }
};
