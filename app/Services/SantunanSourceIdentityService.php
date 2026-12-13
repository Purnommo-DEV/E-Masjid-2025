<?php

namespace App\Services;

use App\Models\SantunanParticipation;
use App\Models\SantunanSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SantunanSourceIdentityService
{
    public function available(): bool
    {
        return Schema::hasTable('santunan_sources') && Schema::hasTable('santunan_source_aliases')
            && Schema::hasColumn('santunan_participations', 'source_id') && Schema::hasColumn('santunan_coupons', 'source_id');
    }

    public function find(?string $name, ?int $id = null): ?SantunanSource
    {
        if (! $this->available()) { return null; }
        if ($id !== null) { return SantunanSource::find($id); }
        if ($name === null || trim($name) === '') { return null; }
        $sourceId = DB::table('santunan_source_aliases')->whereRaw('BINARY name = ?', [$name])->value('source_id');

        return $sourceId ? SantunanSource::find($sourceId) : SantunanSource::whereRaw('BINARY name = ?', [$name])->first();
    }

    public function ensure(string $name): SantunanSource
    {
        if (trim($name) === '' || mb_strlen($name) > 255) {
            throw ValidationException::withMessages(['sumber_informasi' => 'Nama Source kosong atau terlalu panjang.']);
        }

        return DB::transaction(function () use ($name): SantunanSource {
            $source = $this->find($name) ?? SantunanSource::whereRaw('BINARY name = ?', [$name])
                ->firstOrCreate(['name' => $name], ['is_active' => true]);
            $this->alias($source, $name);

            return $source;
        });
    }

    public function alias(SantunanSource $source, string $name): void
    {
        $owner = DB::table('santunan_source_aliases')->where('name', $name)->lockForUpdate()->first();
        $named = SantunanSource::where('name', $name)->first();
        if (($owner && (int) $owner->source_id !== $source->id) || ($named && $named->id !== $source->id)) {
            throw ValidationException::withMessages(['nama_baru' => 'Nama/alias dimiliki Source berbeda. Penggabungan otomatis tidak diperbolehkan.']);
        }
        if (! $owner) {
            DB::table('santunan_source_aliases')->insert(['source_id' => $source->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function bind(SantunanParticipation $record): void
    {
        if (! $this->available()) {
            if ($record->isDirty('source_id') && $record->source_id !== null) {
                throw ValidationException::withMessages(['source_id' => 'Migration identitas Source belum dijalankan.']);
            }
            unset($record->source_id);
            return;
        }
        if ($record->isDirty('source_id') && $record->source_id !== null) {
            $source = $this->find(null, (int) $record->source_id);
            if (! $source || (! $source->is_active && (! $record->exists || $record->getOriginal('source_id') != $source->id))) {
                throw ValidationException::withMessages(['source_id' => 'Source tidak tersedia atau nonaktif.']);
            }
            $record->sumber_informasi = $source->name;
        } elseif (! $record->exists || $record->isDirty('sumber_informasi') || $record->source_id === null) {
            if (filled($record->sumber_informasi)) {
                $source = $this->ensure($record->sumber_informasi);
                if (! $source->is_active && (! $record->exists || $record->source_id != $source->id)) {
                    throw ValidationException::withMessages(['sumber_informasi' => 'Source nonaktif tidak menerima partisipasi baru.']);
                }
                $record->source_id = $source->id;
            }
        }
    }

    public function label(?string $name, ?int $id = null): string
    {
        return $this->find($name, $id)?->name ?? (filled($name) ? $name : '(Tanpa Sumber)');
    }

    public function rename(SantunanSource $source, string $name): void
    {
        $this->alias($source, $source->name);
        $this->alias($source, $name);
        $source->update(['name' => $name]);
    }
}
