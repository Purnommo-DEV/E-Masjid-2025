<?php

namespace App\Services;

use App\Models\SantunanParticipation;
use App\Models\SantunanRamadhanAgeSetting;
use Illuminate\Database\Eloquent\Builder;

class SantunanParticipationQueryService
{
    public function __construct(private readonly SantunanAgeValidationService $ages) {}

    public function query(): Builder
    {
        $query = SantunanParticipation::query()
            ->join('santunan_persons', 'santunan_persons.id', '=', 'santunan_participations.person_id')
            ->select([
                // Each output name must be unique when DataTables wraps this query for counts.
                // sumber_informasi is selected exactly once below, with its existing public name.
                'santunan_participations.id',
                'santunan_participations.person_id',
                'santunan_participations.tahun_program',
                'santunan_participations.kategori',
                'santunan_participations.umur',
                'santunan_participations.umur_satuan',
                'santunan_participations.alamat',
                'santunan_participations.rt',
                'santunan_participations.rw',
                'santunan_participations.nama_rt',
                'santunan_participations.nama_orang_tua',
                'santunan_participations.pekerjaan_orang_tua',
                'santunan_participations.no_wa',
                'santunan_participations.status',
                'santunan_participations.catatan_tambahan',
                'santunan_participations.catatan_admin',
                'santunan_participations.ip_address',
                'santunan_participations.legacy_registration_id',
                'santunan_participations.verified_at',
                'santunan_participations.verified_by',
                'santunan_participations.created_at',
                'santunan_participations.updated_at',
                'santunan_persons.nama_lengkap',
                'santunan_persons.nama_panggilan',
                'santunan_persons.tanggal_lahir',
                'santunan_persons.jenis_kelamin',
            ]);
        if (app(SantunanSourceIdentityService::class)->available()) {
            $query->leftJoin('santunan_sources as source_identity', 'source_identity.id', '=', 'santunan_participations.source_id')
                ->addSelect('santunan_participations.source_id')
                ->selectRaw('COALESCE(source_identity.name, santunan_participations.sumber_informasi) AS sumber_informasi');
        } else {
            $query->addSelect('santunan_participations.sumber_informasi');
        }
        return $query;
    }

    public function withRegistrationYear(Builder $query): Builder
    {
        // Aggregate the complete annual history before any outer year/source/status filters.
        // Historical imports retain tahun_program; created_at is not registration evidence.
        $history = SantunanParticipation::query()->select('person_id')
            ->selectRaw('MIN(tahun_program) AS tahun_terdaftar')
            ->where('tahun_program', '>', 0)->groupBy('person_id');

        return $query->leftJoinSub($history, 'registration_history', function ($join): void {
            $join->on('registration_history.person_id', '=', 'santunan_participations.person_id');
        })->addSelect('registration_history.tahun_terdaftar');
    }

    public function apply(Builder $query, array $filters, ?SantunanRamadhanAgeSetting $setting = null): Builder
    {
        if (($filters['verification'] ?? null) === 'verified') {
            $query->whereNotNull('santunan_participations.verified_at');
        } elseif (($filters['verification'] ?? null) === 'unverified') {
            $query->whereNull('santunan_participations.verified_at');
        }
        $query->forYear((int) $filters['tahun'])
            ->when(($filters['source_id'] ?? null) || ($filters['sumber_informasi'] ?? null), function (Builder $q) use ($filters): void {
                $identity = app(SantunanSourceIdentityService::class);
                $source = $identity->find($filters['sumber_informasi'] ?? null, isset($filters['source_id']) ? (int) $filters['source_id'] : null);
                if ($source) {
                    $aliases = \Illuminate\Support\Facades\DB::table('santunan_source_aliases')->where('source_id', $source->id)->pluck('name')->all();
                    $q->where(fn (Builder $inner) => $inner->where('santunan_participations.source_id', $source->id)
                        ->orWhere(fn (Builder $legacy) => $legacy->whereNull('santunan_participations.source_id')
                            ->whereIn(\Illuminate\Support\Facades\DB::raw('BINARY santunan_participations.sumber_informasi'), $aliases)));
                } elseif ($filters['source_id'] ?? null) { $q->whereRaw('1=0'); }
                else { $q->where('santunan_participations.sumber_informasi', $filters['sumber_informasi']); }
            })
            ->when($filters['kategori'] ?? null, fn (Builder $q, string $value) => $q->where('santunan_participations.kategori', $value))
            ->when($filters['rt'] ?? null, fn (Builder $q, string $value) => $q->where('santunan_participations.rt', $value))
            ->when($filters['rw'] ?? null, fn (Builder $q, string $value) => $q->where('santunan_participations.rw', $value))
            ->when($filters['umur_value'] ?? null, function (Builder $q, int $value) use ($filters): void {
                $q->where('santunan_participations.umur', $value);
                if ($filters['umur_satuan'] ?? null) {
                    $q->where('santunan_participations.umur_satuan', $filters['umur_satuan']);
                }
            })
            ->when($filters['jenis_kelamin'] ?? null, fn (Builder $q, string $value) => $q->where('santunan_persons.jenis_kelamin', $value))
            ->when($filters['search'] ?? null, function (Builder $q, string $value): void {
                $search = '%'.$value.'%';
                $q->where(fn (Builder $nameQuery) => $nameQuery
                    ->where('santunan_persons.nama_lengkap', 'like', $search)
                    ->orWhere('santunan_persons.nama_panggilan', 'like', $search));
            });

        if ($filters['status_usia'] ?? null) {
            $this->ages->applyStatusFilter(
                $query,
                $filters['status_usia'],
                $setting ?? $this->ages->settingForYear((int) $filters['tahun']),
            );
        }

        return $query;
    }
}
