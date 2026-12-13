<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SantunanSnapshotService
{
    public function __construct(private readonly SantunanCouponService $coupons,
        private readonly SantunanParticipationQueryService $queries, private readonly SantunanAgeValidationService $ages) {}

    public function years(): array
    {
        $years = DB::table('santunan_participations')->pluck('tahun_program')
            ->merge(DB::table('santunan_coupon_settings')->pluck('tahun_program'))
            ->merge(DB::table('santunan_ramadhan_age_settings')->pluck('tahun_program'))
            ->merge(DB::table('santunan_coupons')->pluck('tahun_program'))->map(fn ($year) => (int) $year)->unique()->sort()->values();
        return $years->all();
    }

    public function snapshot(int $year): array
    {
        $age = $this->ages->settingForYear($year);
        $rows = $this->queries->query()->forYear($year)->orderBy('santunan_participations.id')->get();
        $setting = DB::table('santunan_coupon_settings')->where('tahun_program', $year)->first();
        $issued = DB::table('santunan_coupons')->where('tahun_program', $year)->orderBy('number')->get();
        $eligible = $this->coupons->eligible($year);
        $active = collect();
        if ($setting?->finalized_at) {
            try { [, $active] = $this->coupons->active($year); }
            catch (ValidationException $error) {
                // active() rejects an empty canonical set; expose a complete empty set, never invent numbers.
                if ($eligible->keys()->intersect($issued->pluck('participation_id'))->isNotEmpty()) { throw $error; }
            }
        }
        $catalog = DB::table('santunan_sources')->orderBy('id')->get()->keyBy('id');
        $aliases = DB::table('santunan_source_aliases')->pluck('source_id', 'name')->all();
        $resolve = fn ($id, $name) => $id !== null
            ? ($catalog->has((int) $id) ? (int) $id : null)
            : (isset($aliases[(string) $name]) ? (int) $aliases[(string) $name] : null);
        $sources = [];
        foreach ($catalog as $source) {
            $sources[(int) $source->id] = ['external_source_id' => (int) $source->id, 'name' => $source->name,
                'is_active' => (bool) $source->is_active, 'groups' => [],
                'counts' => ['registered_dhuafa' => 0, 'registered_yatim_dhuafa' => 0, 'active_numbered' => 0, 'printable' => 0], 'participants' => []];
        }
        $summary = ['total_sources' => count($sources), 'total_registered' => $rows->count(), 'total_active_numbered' => $active->count(),
            'issued_not_active' => $issued->count() - $active->count(),
            'total_printable' => 0, 'eligible_unnumbered' => $eligible->keys()->diff($issued->pluck('participation_id'))->count(),
            'unverified' => 0, 'over_age' => 0, 'needs_age_verification' => 0];
        $conflicts = []; $state = []; $byId = $rows->keyBy('id');
        foreach ($rows as $row) {
            $sourceId = $resolve($row->source_id, $row->sumber_informasi);
            $evaluation = $this->ages->evaluate($row, $age)['status'];
            $summary['unverified'] += $row->verified_at === null ? 1 : 0;
            $summary['over_age'] += $evaluation === SantunanAgeValidationService::OVER_LIMIT ? 1 : 0;
            $summary['needs_age_verification'] += $evaluation === SantunanAgeValidationService::NEEDS_VERIFICATION ? 1 : 0;
            if ($sourceId !== null) {
                $sources[$sourceId]['counts']['registered_'.$row->kategori]++;
                $sources[$sourceId]['groups'][] = $row->kategori;
            } else {
                $conflicts[] = ['type' => 'UNMAPPED_PARTICIPATION_SOURCE', 'participation_id' => $row->id,
                    'current_source_name' => $row->sumber_informasi, 'requires_review' => true];
            }
            $state[] = [$row->id, $sourceId, $row->sumber_informasi, $row->nama_lengkap, $row->jenis_kelamin,
                $row->kategori, $row->verified_at !== null, $evaluation];
        }
        $activeIds = $active->pluck('participation_id')->all();
        foreach ($issued as $coupon) {
            $row = $byId->get($coupon->participation_id);
            if (! $row) { continue; }
            $current = $resolve($row->source_id, $row->sumber_informasi);
            $original = $resolve($coupon->source_id, $coupon->source);
            if ($original !== null && in_array($coupon->participation_id, $activeIds)) { $sources[$original]['counts']['active_numbered']++; }
            if ($current === null || $original === null || $current !== $original) {
                $conflicts[] = ['type' => $current !== null && $original !== null ? 'SOURCE_MOVED_AFTER_ISSUANCE' : 'UNMAPPED_COUPON_SOURCE',
                    'participation_id' => (int) $coupon->participation_id, 'number' => (string) $coupon->number,
                    'issued_source_id' => $original, 'issued_source_name' => $coupon->source,
                    'current_source_id' => $current, 'current_source_name' => $row->sumber_informasi, 'requires_review' => true];
                continue;
            }
            if (! in_array($coupon->participation_id, $activeIds)) { continue; }
            $sources[$current]['participants'][] = ['participation_id' => (int) $row->id, 'number' => (string) $coupon->number,
                'name' => $row->nama_lengkap, 'gender' => $row->jenis_kelamin, 'category' => $row->kategori];
            $sources[$current]['counts']['printable']++;
            $summary['total_printable']++;
        }
        foreach ($sources as &$source) {
            $source['groups'] = array_values(array_unique($source['groups'])); sort($source['groups']);
            usort($source['participants'], fn ($a, $b) => ((int) $a['number'] <=> (int) $b['number']) ?: ($a['participation_id'] <=> $b['participation_id']));
        }
        unset($source);
        usort($conflicts, fn ($a, $b) => [$a['participation_id'], $a['type']] <=> [$b['participation_id'], $b['type']]);
        $period = ['tahun_program' => $year, 'period_key' => $age->period_key, 'label' => $age->periode_ramadhan,
            'age_setting_persisted' => $age->exists, 'finalized' => (bool) $setting?->finalized_at,
            'coupon_revision' => (int) ($setting?->revision ?? 0)];
        $body = ['schema_version' => 1, 'period' => $period, 'coupon_revision' => $period['coupon_revision'],
            'complete' => $period['finalized'] && ! $conflicts && $summary['eligible_unnumbered'] === 0,
            'sources' => array_values($sources), 'conflicts' => $conflicts, 'summary' => $summary];
        $ledger = $issued->map(fn ($c) => [(int) $c->participation_id, (int) $c->number, $resolve($c->source_id, $c->source), $c->source])->all();
        $body['snapshot_revision'] = hash('sha256', json_encode([$body, $state, $ledger,
            $age->tanggal_acuan->format('Y-m-d'), (int) $age->batas_tahun, (int) $age->batas_bulan], JSON_THROW_ON_ERROR));
        $body['generated_at'] = now()->toIso8601String();

        return $body;
    }
}
