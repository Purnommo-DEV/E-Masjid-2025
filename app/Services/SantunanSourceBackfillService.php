<?php

namespace App\Services;

use App\Models\SantunanSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SantunanSourceBackfillService
{
    public function report(): array
    {
        $names = DB::table('santunan_participations')->pluck('sumber_informasi')->merge(DB::table('santunan_coupons')->pluck('source'));
        foreach (DB::table('santunan_coupon_settings')->pluck('configuration') as $json) {
            foreach (json_decode($json, true, 512, JSON_THROW_ON_ERROR)['sources'] ?? [] as $source) { $names->push($source['name']); }
        }
        $names = $names->filter(fn ($name) => $name !== null && $name !== '')->uniqueStrict()->sort(SORT_STRING)->values()->all();
        $warnings = []; $invalid = [];
        foreach ($names as $i => $name) {
            if (trim($name) === '' || mb_strlen($name) > 255) { $invalid[] = $name; }
            foreach (array_slice($names, $i + 1) as $other) {
                $normalize = fn ($value) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
                similar_text($normalize($name), $normalize($other), $similarity);
                if ($normalize($name) === $normalize($other) || $similarity >= 85) {
                    $warnings[] = ['reason' => 'CASE_WHITESPACE_OR_SIMILAR_NAME', 'names' => [$name, $other]];
                }
            }
        }
        if (Schema::hasTable('santunan_source_information_rename_histories')) {
            foreach (DB::table('santunan_source_information_rename_histories')->orderBy('id')->get(['nama_lama', 'nama_baru']) as $history) {
                if (in_array($history->nama_lama, $names, true) || in_array($history->nama_baru, $names, true)) {
                    $warnings[] = ['reason' => 'HISTORICAL_RENAME_REQUIRES_REVIEW', 'names' => [$history->nama_lama, $history->nama_baru]];
                }
            }
        }
        return ['names' => $names, 'warnings' => $warnings, 'invalid_names' => $invalid,
            'unlabelled_participations' => DB::table('santunan_participations')->where(fn ($q) => $q->whereNull('sumber_informasi')->orWhere('sumber_informasi', ''))->count(),
            'unlabelled_coupons' => DB::table('santunan_coupons')->where(fn ($q) => $q->whereNull('source')->orWhere('source', ''))->count()];
    }

    public function apply(?array $mapping = null): array
    {
        $identity = app(SantunanSourceIdentityService::class);
        if (! $identity->available()) { $this->fail('Migration identitas Source belum tersedia.'); }
        if ($mapping !== null && (! isset($mapping['sources']) || ! is_array($mapping['sources']) || ! array_is_list($mapping['sources']))) {
            $this->fail('Mapping sources harus berupa daftar eksplisit.');
        }
        return DB::transaction(function () use ($mapping, $identity): array {
            foreach (['santunan_sources', 'santunan_participations', 'santunan_coupons', 'santunan_coupon_settings'] as $table) {
                DB::table($table)->orderBy('id')->lockForUpdate()->get();
            }
            $report = $this->report();
            if ($report['invalid_names']) { $this->fail('Nama kosong/spasi atau >255 karakter perlu keputusan pemilik.'); }
            if ($mapping === null && $report['warnings']) { $this->fail('Nama mirip/alias/riwayat rename ditemukan. Sediakan mapping yang telah ditinjau pemilik.'); }
            $groups = $mapping['sources'] ?? array_map(fn ($name) => ['name' => $name, 'aliases' => [$name]], $report['names']);
            if (! is_array($groups) || ! array_is_list($groups)) { $this->fail('Mapping sources harus berupa daftar.'); }
            $covered = []; $plans = []; $targets = [];
            foreach ($groups as $group) {
                if (! is_array($group) || ! is_string($group['name'] ?? null) || trim($group['name']) === '' || mb_strlen($group['name']) > 255
                    || ! is_array($group['aliases'] ?? null)) { $this->fail('Format mapping tidak valid.'); }
                foreach ($group['aliases'] as $alias) { if (! is_string($alias)) { $this->fail('Alias harus berupa string.'); } }
                $aliases = array_values(array_unique(array_merge([$group['name']], $group['aliases']), SORT_STRING));
                $owners = [];
                foreach ($aliases as $alias) {
                    if (! is_string($alias) || trim($alias) === '' || mb_strlen($alias) > 255 || isset($covered[$alias])) { $this->fail('Alias tidak valid atau terdaftar di beberapa Source.'); }
                    $covered[$alias] = true;
                    if ($owner = $identity->find($alias)) { $owners[] = $owner->id; }
                    foreach (['santunan_participations' => 'sumber_informasi', 'santunan_coupons' => 'source'] as $table => $column) {
                        $owners = array_merge($owners, DB::table($table)->whereRaw('BINARY '.$column.' = ?', [$alias])->whereNotNull('source_id')->pluck('source_id')->all());
                    }
                }
                if (isset($group['id'])) {
                    if (! SantunanSource::find($group['id'])) { $this->fail('ID Source mapping tidak ditemukan.'); }
                    $owners[] = (int) $group['id'];
                }
                $owners = array_values(array_unique(array_map('intval', $owners)));
                if (count($owners) > 1) { $this->fail('Mapping menggabungkan ID Source berbeda. Ditolak.'); }
                $target = $owners[0] ?? null;
                if ($target !== null && isset($targets[$target])) { $this->fail('Satu ID ditargetkan oleh beberapa grup.'); }
                if ($target !== null) { $targets[$target] = true; }
                $plans[] = [$group['name'], $aliases, $target];
            }
            if (array_diff($report['names'], array_keys($covered))) { $this->fail('Mapping belum mencakup seluruh nama aktual.'); }
            $updated = ['participations' => 0, 'coupons' => 0];
            foreach ($plans as [$name, $aliases, $target]) {
                $source = $target ? SantunanSource::findOrFail($target) : $identity->ensure($name);
                // Binding aliases does not rename an existing official Source.
                foreach ($aliases as $alias) {
                    $identity->alias($source, $alias);
                    foreach (['santunan_participations' => ['sumber_informasi', 'participations'], 'santunan_coupons' => ['source', 'coupons']] as $table => [$column, $key]) {
                        $updated[$key] += DB::table($table)->whereNull('source_id')->whereRaw('BINARY '.$column.' = ?', [$alias])->update(['source_id' => $source->id]);
                    }
                }
            }
            return $updated;
        });
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['mapping' => $message]); }
}
