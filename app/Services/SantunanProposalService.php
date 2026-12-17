<?php

namespace App\Services;

use App\Models\SantunanParticipation;
use App\Models\SantunanPerson;
use App\Models\SantunanProposal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SantunanProposalService
{
    public const PERSON_FIELDS = ['nama_lengkap', 'nama_panggilan', 'tanggal_lahir', 'jenis_kelamin'];
    public const ANNUAL_FIELDS = ['tahun_program', 'kategori', 'sumber_informasi', 'source_id', 'umur', 'umur_satuan',
        'nama_orang_tua', 'pekerjaan_orang_tua', 'alamat', 'rt', 'rw', 'nama_rt', 'no_wa', 'catatan_tambahan'];

    public function __construct(private readonly SantunanAgeValidationService $ages, private readonly SantunanIdentityMatcher $matcher) {}

    public function query(array $filters): Builder
    {
        $query = SantunanProposal::query()->where('tahun_program', $filters['tahun']);
        foreach (['kategori', 'sumber_informasi', 'rt', 'rw', 'status'] as $field) {
            if (filled($filters[$field] ?? null)) { $query->where($field, $filters[$field]); }
        }
        if (filled($filters['search'] ?? null)) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn ($q) => $q->where('nama_lengkap', 'like', $search)->orWhere('nama_panggilan', 'like', $search)
                ->orWhere('nama_orang_tua', 'like', $search)->orWhere('nama_pengusul', 'like', $search));
        }
        if (filled($filters['status_usia'] ?? null)) {
            $this->ages->applyStatusFilter($query, $filters['status_usia'], $this->ages->settingForYear((int) $filters['tahun']),
                'santunan_proposals.tanggal_lahir', 'santunan_proposals.kategori');
        }

        return $query;
    }

    public function normalized(array $data): array
    {
        foreach (['rt', 'rw', 'nama_rt', 'nama_panggilan', 'pekerjaan_orang_tua', 'no_wa', 'catatan_tambahan', 'catatan_usulan'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? trim((string) $data[$field]) : null;
        }
        $data['tanggal_lahir'] = filled($data['tanggal_lahir'] ?? null) ? \Carbon\Carbon::parse($data['tanggal_lahir'])->toDateString() : null;
        $identity = app(SantunanSourceIdentityService::class);
        if (filled($data['source_id'] ?? null)) {
            $source = $identity->find(null, (int) $data['source_id']);
            if (! $source || ! $source->is_active) { $this->fail('Sumber informasi tidak tersedia atau nonaktif.'); }
            $data['sumber_informasi'] = $source->name;
        }

        return $this->ages->normalizeRegistration($data, $this->ages->settingForYear((int) $data['tahun_program']));
    }

    public function update(int $id, int $revision, array $data): SantunanProposal
    {
        return DB::transaction(function () use ($id, $revision, $data) {
            $this->lockApprovalQueue();
            $proposal = SantunanProposal::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->assertPending($proposal, $revision);
            if ((int) $data['tahun_program'] !== $proposal->tahun_program) { $this->fail('Tahun usulan tidak dapat dipindahkan.'); }
            $proposal->fill($data)->forceFill(['revision' => $revision + 1])->save();

            return $proposal;
        }, 3);
    }

    public function delete(int $id, int $revision): void
    {
        DB::transaction(function () use ($id, $revision): void {
            $this->lockApprovalQueue();
            $proposal = SantunanProposal::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->assertPending($proposal, $revision);
            $proposal->delete();
        }, 3);
    }

    public function review(array $ids, array $versions): array
    {
        $proposals = SantunanProposal::whereIn('id', $ids)->orderBy('id')->get();
        if ($proposals->count() !== count($ids)) { $this->fail('Pilihan usulan tidak lengkap. Muat ulang daftar.'); }

        return $proposals->map(function ($proposal) use ($versions) {
            $this->assertPending($proposal, $versions[$proposal->id] ?? -1);
            $match = $this->matcher->match($this->normalized($proposal->only(array_merge(self::PERSON_FIELDS, self::ANNUAL_FIELDS))));
            $existing = $match['person'] ? SantunanParticipation::where('person_id', $match['person']->id)->forYear($proposal->tahun_program)->exists() : false;

            return ['id' => $proposal->id, 'nama' => $proposal->nama_lengkap, 'status' => $match['status'],
                'existing_name' => $match['person']?->nama_lengkap, 'already_registered' => $existing, 'candidates' => $match['candidates']];
        })->all();
    }

    public function decide(array $ids, array $versions, string $action, ?string $reason, array $choices, ?string $ip): array
    {
        return DB::transaction(function () use ($ids, $versions, $action, $reason, $choices, $ip): array {
            // A stable proposal row serializes approvals, including different proposals for the same identity.
            // Update/delete acquire this same lock before their target row locks.
            $this->lockApprovalQueue();
            $proposals = SantunanProposal::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($proposals->count() !== count($ids)) { $this->fail('Pilihan usulan tidak lengkap. Seluruh batch dibatalkan.'); }
            $result = ['processed' => 0, 'already_processed' => 0, 'created' => 0, 'linked' => 0];
            foreach ($proposals as $proposal) {
                if ($proposal->status === $action) { $result['already_processed']++; continue; }
                $this->assertPending($proposal, $versions[$proposal->id] ?? -1);
                if ($action === 'rejected') {
                    $proposal->forceFill(['status' => 'rejected', 'alasan_penolakan' => $reason, 'rejected_at' => now(), 'revision' => $proposal->revision + 1])->save();
                } else {
                    $data = $this->normalized($proposal->only(array_merge(self::PERSON_FIELDS, self::ANNUAL_FIELDS)));
                    $match = $this->matcher->match($data);
                    $person = $match['person'];
                    if ($match['status'] === 'ambiguous') {
                        $chosen = $choices[$proposal->id] ?? null;
                        if (! $chosen || ! in_array($chosen, array_column($match['candidates'], 'person_id'), true)) {
                            $this->fail('Identitas '.$proposal->nama_lengkap.' perlu dikonfirmasi. Ulangi review approval; seluruh batch dibatalkan.');
                        }
                        $person = SantunanPerson::whereKey($chosen)->firstOrFail();
                    }
                    $person = $person ? SantunanPerson::whereKey($person->id)->lockForUpdate()->firstOrFail()
                        : SantunanPerson::create(collect($data)->only(self::PERSON_FIELDS)->all());
                    $participation = SantunanParticipation::where('person_id', $person->id)->forYear($proposal->tahun_program)->lockForUpdate()->first();
                    if (! $participation) {
                        $participation = SantunanParticipation::create(collect($data)->only(self::ANNUAL_FIELDS)->all() + [
                            'person_id' => $person->id, 'status' => 'baru', 'verified_at' => null, 'verified_by' => null, 'ip_address' => $ip,
                        ]);
                        $result['created']++;
                    } else {
                        // Preserve existing participant fields and verification when linking to an existing annual record.
                        $result['linked']++;
                    }
                    $proposal->forceFill(['status' => 'approved', 'person_id' => $person->id, 'participation_id' => $participation->id,
                        'approved_at' => now(), 'revision' => $proposal->revision + 1])->save();
                }
                $result['processed']++;
            }

            return $result;
        }, 3);
    }

    private function lockApprovalQueue(): void { SantunanProposal::orderBy('id')->lockForUpdate()->first(); }

    private function assertPending(SantunanProposal $proposal, int $revision): void
    {
        if ($proposal->status !== 'pending' || $proposal->revision !== $revision) {
            $this->fail('Usulan '.$proposal->id.' sudah diproses atau berubah. Muat ulang daftar sebelum melanjutkan.');
        }
    }

    private function fail(string $message): never { throw ValidationException::withMessages(['proposal' => $message]); }
}
