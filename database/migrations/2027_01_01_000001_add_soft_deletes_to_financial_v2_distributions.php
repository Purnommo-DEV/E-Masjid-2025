<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_v2_distributions', fn (Blueprint $table) => $table->softDeletes());
    }

    public function down(): void
    {
        throw new RuntimeException('Metadata penghapusan penyaluran merupakan riwayat audit dan tidak boleh dihapus otomatis.');
    }
};
