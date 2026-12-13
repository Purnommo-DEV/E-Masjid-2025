<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('santunan_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 255)->collation('utf8mb4_bin')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('santunan_source_aliases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_id')->constrained('santunan_sources')->restrictOnDelete();
            $table->string('name', 255)->collation('utf8mb4_bin')->unique();
            $table->timestamps();
        });
        foreach (['santunan_participations', 'santunan_coupons'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('source_id')->nullable()->constrained('santunan_sources')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['santunan_coupons', 'santunan_participations'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('source_id'));
        }
        Schema::dropIfExists('santunan_source_aliases');
        Schema::dropIfExists('santunan_sources');
    }
};
