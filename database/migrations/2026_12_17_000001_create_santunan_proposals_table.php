<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('santunan_proposals', function (Blueprint $table): void {
            $table->id();
            $table->year('tahun_program');
            $table->string('nama_lengkap', 150);
            $table->string('nama_panggilan', 60)->nullable();
            $table->enum('kategori', ['dhuafa', 'yatim_dhuafa']);
            $table->date('tanggal_lahir')->nullable();
            $table->enum('jenis_kelamin', ['L', 'P']);
            $table->unsignedInteger('umur');
            $table->enum('umur_satuan', ['tahun', 'bulan', 'hari']);
            $table->string('nama_orang_tua', 255);
            $table->string('pekerjaan_orang_tua', 255)->nullable();
            $table->text('alamat');
            $table->string('rt', 5)->nullable();
            $table->string('rw', 5)->nullable();
            $table->string('nama_rt', 150)->nullable();
            $table->string('sumber_informasi', 255);
            // Source identity is optional on older installations, just as in participant input.
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('no_wa', 30)->nullable();
            $table->text('catatan_tambahan')->nullable();
            $table->string('nama_pengusul', 150);
            $table->text('catatan_usulan')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->text('alasan_penolakan')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignUuid('person_id')->nullable()->constrained('santunan_persons')->nullOnDelete();
            $table->foreignId('participation_id')->nullable()->constrained('santunan_participations')->nullOnDelete();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->index(['tahun_program', 'status'], 'santunan_proposal_year_status_ix');
            $table->index(['tahun_program', 'rw', 'rt'], 'santunan_proposal_region_ix');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('santunan_proposals');
    }
};
