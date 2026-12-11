<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('santunan_participations', function (Blueprint $table): void {
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['tahun_program', 'verified_at'], 'santunan_year_verified_ix');
        });
    }

    public function down(): void
    {
        Schema::table('santunan_participations', function (Blueprint $table): void {
            $table->dropForeign(['verified_by']);
            $table->dropIndex('santunan_year_verified_ix');
            $table->dropColumn(['verified_at', 'verified_by']);
        });
    }
};
