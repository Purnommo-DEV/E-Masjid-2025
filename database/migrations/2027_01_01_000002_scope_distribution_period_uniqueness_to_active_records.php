<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('financial_v2_distributions', 'active_period_guard')) {
            Schema::table('financial_v2_distributions', function (Blueprint $table): void {
                $table->unsignedTinyInteger('active_period_guard')->nullable()->storedAs('CASE WHEN deleted_at IS NULL THEN 1 ELSE NULL END');
                $table->unique(['accounting_entity_id', 'program_id', 'starts_on', 'ends_on', 'active_period_guard'], 'fv2_distribution_active_period_uq');
            });
        }
        if (! Schema::hasIndex('financial_v2_distributions', 'fv2_distribution_program_archive_ix')) {
            Schema::table('financial_v2_distributions', fn (Blueprint $table) => $table->index(['program_id', 'deleted_at'], 'fv2_distribution_program_archive_ix'));
        }
        if (Schema::hasIndex('financial_v2_distributions', 'fv2_distribution_period_uq')) {
            Schema::table('financial_v2_distributions', fn (Blueprint $table) => $table->dropUnique('fv2_distribution_period_uq'));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Arsip dan penyaluran pengganti harus dipertahankan; rollback constraint memerlukan pemeriksaan manual.');
    }
};
