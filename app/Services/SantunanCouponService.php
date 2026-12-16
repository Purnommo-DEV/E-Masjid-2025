<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SantunanCouponService
{
    private array $sourceLabels = [];
    public function __construct(private readonly SantunanParticipationQueryService $queries, private readonly SantunanAgeValidationService $ages, private readonly SantunanCouponRegionService $regions) {}

    public function eligible(int $year, bool $withRegistrationYear = false): Collection
    {
        $setting = $this->ages->settingForYear($year);

        $query = $this->queries->query();
        if ($withRegistrationYear) { $query = $this->queries->withRegistrationYear($query); }

        return $this->queries->apply($query, ['tahun' => $year, 'verification' => 'verified'], $setting)
            ->whereIn('santunan_participations.kategori', \App\Models\SantunanParticipation::CATEGORIES)->get()
            ->filter(fn ($record) => $this->ages->evaluate($record, $setting)['status'] === SantunanAgeValidationService::ELIGIBLE)
            ->keyBy('id');
    }

    public function state(int $year): array
    {
        $this->sourceLabels = [];
        $setting = DB::table('santunan_coupon_settings')->where('tahun_program', $year)->first();
        $records = $this->eligible($year);
        $issued = $this->issued($year);
        $config = $setting ? json_decode($setting->configuration, true) : ['mode' => 'automatic', 'start' => 1, 'sources' => []];
        $config = $this->normalizeConfiguration($config);
        $names = $this->queries->query()->forYear($year)->get()->toBase()
            ->map(fn ($record) => $this->source($record->sumber_informasi, $record->source_id))->merge($issued->pluck('source'))->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE);
        $known = collect($config['sources'])->pluck('name')->all();
        foreach ($names as $name) {
            if (! in_array($name, $known, true)) {
                $config['sources'][] = ['name' => $name, 'color' => '#047857', 'is_rt' => false, 'start' => 1];
            }
        }
        $sources = collect($config['sources'])->map(function ($source) use ($records, $issued): array {
            $sourceRecords = $records->filter(fn ($record) => $this->source($record->sumber_informasi, $record->source_id) === $source['name']);
            $source['count'] = $sourceRecords->count();
            $regionLabels = $sourceRecords->toBase()->map(fn ($record) => $this->regions->label($record));
            $source['region_count'] = $regionLabels->filter()->unique()->count();
            $source['unresolved_region_count'] = $regionLabels->filter(fn ($region) => $region === null)->count();
            $source['snapshot_grouping_mismatch'] = $issued->where('source', $source['name'])
                ->filter(fn ($coupon) => $records->has($coupon->participation_id)
                    && $coupon->region !== ($source['is_rt'] ? $this->regions->label($records->get($coupon->participation_id)) : null))->count();
            $activeCoupons = $issued->where('source', $source['name'])->filter(fn ($coupon) => $records->has($coupon->participation_id));
            $byParticipant = $activeCoupons->keyBy('participation_id');
            $exportOrder = $this->regions->sorted($activeCoupons->map(fn ($coupon) => $records->get($coupon->participation_id)), $source['is_rt'])
                ->map(fn ($record) => (int) $byParticipant->get($record->id)->number)->values();
            $source['number_order_mismatch'] = $exportOrder->all() !== $exportOrder->sort()->values()->all();
            $numbers = $issued->where('source', $source['name'])->pluck('number');
            $source['issued_count'] = $numbers->count();
            $source['issued_range'] = $this->ranges($numbers);
            $source['active_count'] = $issued->where('source', $source['name'])
                ->filter(fn ($coupon) => $records->has($coupon->participation_id))->count();
            $source['pending_count'] = $records->filter(fn ($record) => $this->source($record->sumber_informasi, $record->source_id) === $source['name'])
                ->keys()->diff($issued->pluck('participation_id'))->count();

            return $source;
        })->values()->all();

        return [
            'configuration' => array_merge($config, ['sources' => $sources]),
            'revision' => (int) ($setting?->revision ?? 0),
            'has_saved_configuration' => $setting !== null,
            'reset_token' => $this->resetToken($year, $setting, $issued),
            'preview_context' => $this->previewContext($year, $records, $issued, (bool) $setting?->finalized_at, $setting?->id),
            'can_export' => (bool) $setting?->finalized_at && $issued->contains(fn ($coupon) => $records->has($coupon->participation_id)),
            'finalized_at' => $setting?->finalized_at,
            'changed' => $setting?->finalized_at && $setting->fingerprint !== $this->fingerprint($records),
            'total' => $records->count(), 'issued' => $issued->count(),
            'invalid' => $issued->filter(fn ($coupon) => ! $records->has($coupon->participation_id))->count(),
            'pending' => $records->keys()->diff($issued->pluck('participation_id'))->count(),
            'last' => (int) ($issued->max('number') ?? 0),
        ];
    }

    public function preview(int $year, array $config, bool $newSetting = false): array
    {
        $this->sourceLabels = [];
        $config = $this->normalizeConfiguration($config);
        $records = $this->eligible($year);
        $issued = $this->issued($year);
        $setting = DB::table('santunan_coupon_settings')->where('tahun_program', $year)->first();
        $finalized = (bool) $setting?->finalized_at;
        $names = collect($config['sources'])->pluck('name');
        $required = $records->toBase()->map(fn ($record) => $this->source($record->sumber_informasi, $record->source_id))->merge($issued->pluck('source'))->unique();
        if ($required->diff($names)->isNotEmpty() || $names->duplicates()->isNotEmpty()) {
            $this->fail('Daftar sumber berubah atau berulang. Muat ulang pengaturan.');
        }
        $pending = $records->except($issued->pluck('participation_id')->all());
        $next = $finalized ? ((int) $issued->max('number') + 1) : (int) $config['start'];
        $rows = [];
        $sources = [];
        foreach ($config['sources'] as $source) {
            $group = ($finalized ? $pending : $records)->filter(fn ($record) => $this->source($record->sumber_informasi, $record->source_id) === $source['name']);
            $start = ! $finalized && $config['mode'] === 'manual' ? (int) $source['start'] : $next;
            if ($group->isNotEmpty() && $start !== $next) {
                $this->fail('Rentang harus berkesinambungan sesuai urutan sumber, tanpa duplikasi, overlap, atau celah.');
            }
            $ordinal = (int) ($issued->where('source', $source['name'])->max('ordinal') ?? 0);
            $groupPlan = [];
            // Finish source -> numeric RW/RT -> name ordering before assigning any number.
            foreach ($this->regions->groups($group, $source['is_rt']) as $region => $recipients) {
                $groupStart = $next;
                foreach ($recipients as $record) {
                    if ($next > 1000000000) {
                        $this->fail('Nomor kupon terakhir melewati batas 1.000.000.000.');
                    }
                    $rows[] = ['tahun_program' => $year, 'participation_id' => $record->id, 'number' => $next++,
                        'source' => $source['name'], 'region' => $source['is_rt'] && $region !== '' ? $region : null, 'ordinal' => ++$ordinal];
                    if (app(SantunanSourceIdentityService::class)->available()) {
                        $rows[array_key_last($rows)]['source_id'] = app(SantunanSourceIdentityService::class)->find($record->sumber_informasi, $record->source_id)?->id;
                    }
                }
                $groupPlan[] = ['region' => $region !== '' ? $region : null, 'count' => $recipients->count(), 'start' => $groupStart, 'end' => $next - 1];
            }
            $regions = $group->toBase()->map(fn ($record) => $this->regions->label($record));
            $sources[] = ['name' => $source['name'], 'is_rt' => $source['is_rt'], 'count' => $group->count(), 'start' => $group->isEmpty() ? null : $start,
                'end' => $group->isEmpty() ? null : $next - 1, 'region_count' => $regions->filter()->unique()->count(),
                'unresolved_region_count' => $regions->filter(fn ($region) => $region === null)->count(), 'groups' => $groupPlan];
        }

        $result = ['sources' => $sources, 'total' => count($rows), 'last' => $next - 1, 'append_only' => $finalized,
            'fingerprint' => $this->fingerprint($records), 'rows' => $rows];
        $result['preview_context'] = $this->previewContext($year, $records, $issued, $finalized, $newSetting ? null : $setting?->id);
        // The confirmed token also binds the exact participant/number/group assignment.
        $plan = array_map(fn ($row) => [$row['participation_id'], $row['number'], $row['source'], $row['region'], $row['ordinal']], $rows);
        $result['token'] = hash('sha256', json_encode([$config, $result['preview_context'], $plan]));

        return $result;
    }

    public function save(int $year, array $config, int $revision, bool $finalize, bool $adjust, ?string $token): array
    {
        $this->sourceLabels = [];
        $config = $this->normalizeConfiguration($config);
        // Read IDs before the transaction so its consistent snapshot starts after locks are acquired.
        $personIds = \App\Models\SantunanParticipation::forYear($year)->pluck('person_id')->unique()->sort()->values();

        return DB::transaction(function () use ($year, $config, $revision, $finalize, $adjust, $token, $personIds): array {
            $newSetting = DB::table('santunan_coupon_settings')->insertOrIgnore(['tahun_program' => $year, 'configuration' => json_encode($config), 'created_at' => now(), 'updated_at' => now()]) > 0;
            $setting = DB::table('santunan_coupon_settings')->where('tahun_program', $year)->lockForUpdate()->first();
            if ((int) $setting->revision !== $revision) {
                throw ValidationException::withMessages(['revision' => 'Pengaturan telah diubah. Muat ulang sebelum melanjutkan.']);
            }
            if ($setting->finalized_at && (! $adjust || ! $finalize)) {
                $this->fail('Kupon sudah final. Gunakan penyesuaian eksplisit; nomor terbit tetap dipertahankan.');
            }
            // Match verification lock order: person first, then annual participation.
            \App\Models\SantunanPerson::whereIn('id', $personIds)->orderBy('id')->lockForUpdate()->get();
            \App\Models\SantunanParticipation::forYear($year)->orderBy('id')->lockForUpdate()->get();
            \App\Models\SantunanRamadhanAgeSetting::where('tahun_program', $year)->lockForUpdate()->first();
            $preview = $this->preview($year, $config, $newSetting);
            if ($finalize && (! $token || ! hash_equals($preview['token'], $token))) {
                throw ValidationException::withMessages(['token' => 'Konfigurasi atau data penerima berubah sejak preview. Klik Preview untuk melihat perubahan sebelum menyimpan.']);
            }
            if ($finalize && ! $setting->finalized_at && $preview['total'] === 0) {
                $this->fail('Belum ada penerima yang memenuhi syarat.');
            }
            if ($finalize) {
                foreach ($preview['rows'] as $row) {
                    DB::table('santunan_coupons')->insert($row + ['issued_at' => now()]);
                }
            }
            DB::table('santunan_coupon_settings')->where('id', $setting->id)->update([
                'configuration' => json_encode($config), 'revision' => $revision + 1, 'updated_at' => now(),
                'finalized_at' => $finalize ? now() : null,
                'fingerprint' => $finalize ? $preview['fingerprint'] : null,
            ]);

            return $this->state($year);
        }, 3);
    }

    public function resetState(int $year): array
    {
        // Reset availability must not depend on verification, age eligibility, or exportability.
        $setting = DB::table('santunan_coupon_settings')->where('tahun_program', $year)->first();
        $coupons = DB::table('santunan_coupons')->where('tahun_program', $year)->orderBy('number')->get();

        return ['has_data' => $setting !== null || $coupons->isNotEmpty(),
            'reset_token' => $this->resetToken($year, $setting, $coupons)];
    }

    public function reset(int $year, string $token): array
    {
        return DB::transaction(function () use ($year, $token): array {
            // Same lock order as save: annual settings first, then issued coupons.
            $setting = DB::table('santunan_coupon_settings')->where('tahun_program', $year)->lockForUpdate()->first();
            $coupons = DB::table('santunan_coupons')->where('tahun_program', $year)->orderBy('number')->lockForUpdate()->get();
            if (! $setting && $coupons->isEmpty()) {
                $this->fail('Tidak ada draft atau kupon tersimpan untuk direset. Muat ulang pengaturan.');
            }
            if (! hash_equals($this->resetToken($year, $setting, $coupons), $token)) {
                $this->fail('Data kupon berubah sejak modal dimuat. Muat ulang sebelum mengonfirmasi reset kembali.');
            }
            $deleted = [
                'coupons' => DB::table('santunan_coupons')->where('tahun_program', $year)->delete(),
                'settings' => DB::table('santunan_coupon_settings')->where('tahun_program', $year)->delete(),
            ];

            return ['message' => "Nomor kupon tahun {$year} berhasil direset. Penomoran kembali mulai dari 1.",
                'deleted' => $deleted, 'state' => $this->state($year)];
        }, 3);
    }

    private function resetToken(int $year, ?object $setting, Collection $coupons): string
    {
        return hash('sha256', json_encode([$year, $setting?->id, $setting?->revision, $setting?->configuration,
            $coupons->sortBy('number')->map(fn ($coupon) => [(int) $coupon->id, (int) $coupon->number, (int) $coupon->participation_id])->values()->all(),
        ]));
    }

    public function active(int $year): array
    {
        $this->sourceLabels = [];
        $setting = DB::table('santunan_coupon_settings')->where('tahun_program', $year)->whereNotNull('finalized_at')->first();
        if (! $setting) {
            $this->fail('Finalisasikan nomor kupon terlebih dahulu.');
        }
        $records = $this->eligible($year, true);
        $coupons = $this->issued($year)
            ->filter(fn ($coupon) => $records->has($coupon->participation_id));
        if ($coupons->isEmpty()) {
            $this->fail('Tidak ada kupon final yang masih valid.');
        }

        return [$this->normalizeConfiguration(json_decode($setting->configuration, true)), $coupons, $records];
    }

    public function ranges(Collection $numbers): string
    {
        $ranges = []; $start = null; $end = null;
        foreach ($numbers->sort()->values() as $number) {
            $number = (int) $number;
            if ($start === null) { $start = $end = $number; continue; }
            if ($number === $end + 1) { $end = $number; continue; }
            $ranges[] = $start === $end ? (string) $start : "{$start}–{$end}";
            $start = $end = $number;
        }
        if ($start !== null) { $ranges[] = $start === $end ? (string) $start : "{$start}–{$end}"; }

        return implode(', ', $ranges) ?: '—';
    }

    private function source(?string $name, ?int $id = null): string
    {
        $key = ($id ?? '').'|'.$name;
        return $this->sourceLabels[$key] ??= app(SantunanSourceIdentityService::class)->label($name, $id);
    }

    private function issued(int $year): Collection
    {
        return DB::table('santunan_coupons')->where('tahun_program', $year)->orderBy('number')->get()->map(function ($coupon) {
            $coupon->issued_source_name = $coupon->source;
            $coupon->source = $this->source($coupon->source, $coupon->source_id ?? null);
            return $coupon;
        });
    }

    private function fingerprint(Collection $records): string
    {
        return hash('sha256', $records->sortKeys()->map(fn ($record) => [
            $record->id, $record->sumber_informasi, $record->rt, $record->rw, $record->nama_lengkap,
            $record->tanggal_lahir?->format('Y-m-d'), $record->jenis_kelamin, $record->nama_orang_tua, $record->alamat,
            $record->nama_rt, $this->regions->label($record),
        ])->values()->toJson());
    }

    private function normalizeConfiguration(array $config): array
    {
        return ['mode' => (string) $config['mode'], 'start' => (int) $config['start'],
            'sources' => array_map(fn ($source) => [
                'name' => $this->source((string) $source['name']), 'color' => strtolower($source['color']),
                'is_rt' => (bool) $source['is_rt'], 'start' => (int) $source['start'],
            ], array_values($config['sources']))];
    }

    private function previewContext(int $year, Collection $records, Collection $issued, bool $finalized, ?int $settingId): string
    {
        return hash('sha256', json_encode([$year, $finalized, $settingId, $this->fingerprint($records),
            $issued->sortBy('number')->map(fn ($coupon) => [
                (int) $coupon->participation_id, (int) $coupon->number, $coupon->source, $coupon->region, (int) $coupon->ordinal,
            ])->values()->all(),
        ]));
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['coupon' => $message]); }
}
