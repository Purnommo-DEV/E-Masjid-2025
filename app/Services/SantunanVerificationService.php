<?php

namespace App\Services;

use App\Models\SantunanParticipation;
use App\Models\SantunanPerson;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SantunanVerificationService
{
    public const MAX_RECORDS = 100;

    public const PERSON_FIELDS = ['nama_lengkap', 'tanggal_lahir', 'jenis_kelamin'];

    public const PARTICIPATION_FIELDS = ['kategori', 'alamat', 'rt', 'rw', 'nama_orang_tua', 'pekerjaan_orang_tua'];

    public function setVerification(array $ids, int $year, bool $verified, ?User $actor = null): int
    {
        return DB::transaction(function () use ($ids, $year, $verified, $actor): int {
            // All operations acquire person locks before participation locks.
            $personIds = SantunanParticipation::whereIn('id', $ids)->pluck('person_id')->unique()->sort()->values();
            SantunanPerson::whereIn('id', $personIds)->orderBy('id')->lockForUpdate()->get();
            $records = SantunanParticipation::whereIn('id', $ids)->forYear($year)->orderBy('id')->lockForUpdate()->get();
            if ($records->count() !== count($ids) || count($ids) < 1 || count($ids) > self::MAX_RECORDS) {
                throw ValidationException::withMessages(['ids' => 'Pilihan data tidak valid atau bukan berasal dari tahun terpilih.']);
            }

            $changed = 0;
            foreach ($records as $record) {
                if (($record->verified_at !== null) === $verified) {
                    continue;
                }
                $record->forceFill(['verified_at' => $verified ? now() : null, 'verified_by' => $verified ? $actor?->id : null])->save();
                $this->log($record, $actor, $verified ? 'verified' : 'verification_cancelled', [$year]);
                $changed++;
            }

            return $changed;
        }, 3);
    }

    public function updateRecipient(SantunanParticipation $record, array $personData, array $annualData, ?User $actor = null): array
    {
        return DB::transaction(function () use ($record, $personData, $annualData, $actor): array {
            $person = SantunanPerson::whereKey($record->person_id)->lockForUpdate()->firstOrFail();
            $participations = SantunanParticipation::where('person_id', $person->id)->orderBy('id')->lockForUpdate()->get();
            $current = $participations->firstWhere('id', $record->id);
            abort_unless($current, 404);

            $masterChanged = $this->changed($person, $personData, self::PERSON_FIELDS);
            $annualFields = self::PARTICIPATION_FIELDS;
            if (blank($person->tanggal_lahir) && blank($personData['tanggal_lahir'] ?? null)) {
                array_push($annualFields, 'umur', 'umur_satuan');
            }
            $annualChanged = $this->changed($current, $annualData, $annualFields);
            $affected = $masterChanged ? $participations : collect($annualChanged ? [$current] : []);
            $reset = $affected->filter(fn ($row) => $row->verified_at !== null);
            $years = $reset->pluck('tahun_program')->unique()->sort()->values()->all();
            $person->fill($personData)->save();
            $current->fill($annualData)->save();
            foreach ($reset as $row) {
                $row->forceFill(['verified_at' => null, 'verified_by' => null])->save();
                $this->log($row, $actor, 'verification_reset', $years, $masterChanged ? 'master_person' : 'participation');
            }

            return $years;
        }, 3);
    }

    private function changed($model, array $data, array $fields): bool
    {
        foreach ($fields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $old = $field === 'tanggal_lahir' ? $model->tanggal_lahir?->format('Y-m-d') : $model->getAttribute($field);
            $new = $data[$field] ?? null;
            if ($field === 'tanggal_lahir' && filled($new)) {
                $new = Carbon::parse($new)->format('Y-m-d');
            } elseif ($field === 'umur') {
                $new = (int) $new;
            }
            if (Str::squish((string) $old) !== Str::squish((string) $new)) {
                return true;
            }
        }

        return false;
    }

    private function log(SantunanParticipation $record, ?User $actor, string $event, array $years, ?string $reason = null): void
    {
        $activity = activity('santunan')->performedOn($record);
        $actor ? $activity->causedBy($actor) : $activity->causedByAnonymous();
        $activity->event($event)
            ->withProperties(['participation_id' => $record->id, 'tahun_program' => $record->tahun_program, 'affected_years' => $years, 'reason' => $reason])
            ->log($event);
    }
}
