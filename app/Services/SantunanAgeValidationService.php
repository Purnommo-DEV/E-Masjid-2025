<?php

namespace App\Services;

use App\Models\SantunanRamadhanAgeSetting;
use App\Models\SantunanRamadhanAgeSettingHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use IntlDateFormatter;
use Illuminate\Validation\ValidationException;

class SantunanAgeValidationService
{
    public const CATEGORIES = ['dhuafa', 'yatim_dhuafa'];
    public const ELIGIBLE = 'memenuhi_batas_umur';
    public const OVER_LIMIT = 'melebihi_batas_umur';
    public const NEEDS_VERIFICATION = 'perlu_verifikasi';
    public const MAX_YEARS = 13;
    public const MAX_MONTHS = 11;
    public const LIMIT_LABEL = '13 tahun 11 bulan 0 hari (inklusif)';

    public function settingForYear(int $year): SantunanRamadhanAgeSetting
    {
        $persisted = SantunanRamadhanAgeSetting::query()->where('tahun_program', $year)->first();
        if ($persisted) {
            return $persisted;
        }

        $ramadan = $this->ramadanInfo($year);

        return new SantunanRamadhanAgeSetting([
            'tahun_program' => $year,
            'period_key' => 'ramadhan-'.$ramadan['hijri_year'],
            'periode_ramadhan' => 'Ramadhan '.$ramadan['hijri_year'].' H',
            'tanggal_acuan' => $ramadan['start_date'],
            'batas_tahun' => self::MAX_YEARS,
            'batas_bulan' => self::MAX_MONTHS,
        ]);
    }

    public function updateReferenceDate(int $year, string $date, $user = null, ?string $ipAddress = null, ?string $userAgent = null): SantunanRamadhanAgeSetting
    {
        return DB::transaction(function () use ($year, $date, $user, $ipAddress, $userAgent): SantunanRamadhanAgeSetting {
            $default = $this->settingForYear($year);
            $setting = SantunanRamadhanAgeSetting::query()->where('tahun_program', $year)->lockForUpdate()->first();
            $previous = $setting?->tanggal_acuan?->toDateString();

            if ($setting && $previous === $date) {
                return $setting;
            }

            if ($setting) {
                $setting->update(['tanggal_acuan' => $date]);
            } else {
                $setting = SantunanRamadhanAgeSetting::query()->create([
                    'tahun_program' => $year,
                    'period_key' => $default->period_key,
                    'periode_ramadhan' => $default->periode_ramadhan,
                    'tanggal_acuan' => $date,
                    'batas_tahun' => self::MAX_YEARS,
                    'batas_bulan' => self::MAX_MONTHS,
                ]);
            }
            SantunanRamadhanAgeSettingHistory::query()->create([
                'setting_id' => $setting->id,
                'tahun_program' => $setting->tahun_program,
                'periode_ramadhan' => $setting->periode_ramadhan,
                'tanggal_acuan_sebelumnya' => $previous,
                'tanggal_acuan_baru' => $date,
                'changed_by' => $user?->getAuthIdentifier(),
                'changed_by_label' => $user?->name ?? $user?->email,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent ? mb_substr($userAgent, 0, 500) : null,
                'changed_at' => now(),
            ]);

            return $setting->refresh();
        });
    }

    public function evaluate($record, SantunanRamadhanAgeSetting $setting): array
    {
        if (! in_array($record->kategori, self::CATEGORIES, true)) {
            return ['status' => null, 'label' => 'Tidak berlaku', 'age' => null];
        }

        $birth = $this->birthDate($record->tanggal_lahir);
        $reference = CarbonImmutable::parse($setting->tanggal_acuan)->startOfDay();
        if (! $birth || $birth->greaterThan($reference)) {
            return ['status' => self::NEEDS_VERIFICATION, 'label' => 'Perlu verifikasi', 'age' => null];
        }

        $diff = $birth->diff($reference);
        $age = $diff->y.' tahun '.$diff->m.' bulan'.($diff->d ? ' '.$diff->d.' hari' : '');
        $status = $this->exceedsLimit($diff) ? self::OVER_LIMIT : self::ELIGIBLE;

        return [
            'status' => $status,
            'label' => $status === self::ELIGIBLE ? 'Memenuhi batas umur' : 'Melebihi batas umur',
            'age' => $age,
        ];
    }

    public function applyStatusFilter(Builder $query, string $status, SantunanRamadhanAgeSetting $setting): Builder
    {
        $reference = CarbonImmutable::parse($setting->tanggal_acuan)->toDateString();
        $cutoff = $this->earliestBirth($setting)->toDateString();

        $query->whereIn('santunan_participations.kategori', self::CATEGORIES);

        return match ($status) {
            self::ELIGIBLE => $query->whereNotNull('santunan_persons.tanggal_lahir')
                ->whereDate('santunan_persons.tanggal_lahir', '<=', $reference)
                ->whereDate('santunan_persons.tanggal_lahir', '>=', $cutoff),
            self::OVER_LIMIT => $query->whereNotNull('santunan_persons.tanggal_lahir')
                ->whereDate('santunan_persons.tanggal_lahir', '<', $cutoff),
            self::NEEDS_VERIFICATION => $query->where(fn (Builder $q) => $q
                ->whereNull('santunan_persons.tanggal_lahir')
                ->orWhereDate('santunan_persons.tanggal_lahir', '>', $reference)),
            default => $query,
        };
    }

    private function birthDate($value): ?CarbonImmutable
    {
        if (! $value) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function ramadanInfo(int $year): array
    {
        $formatter = new IntlDateFormatter('en_US@calendar=islamic', IntlDateFormatter::NONE, IntlDateFormatter::NONE, config('app.timezone'), IntlDateFormatter::TRADITIONAL, 'yyyy-M-d');
        $date = CarbonImmutable::create($year, 1, 1, 12, timezone: config('app.timezone'));
        while ($date->year === $year) {
            [$hijriYear, $month, $day] = array_map('intval', explode('-', $formatter->format($date->timestamp)));
            if ($month === 9 && $day === 1) {
                return ['hijri_year' => $hijriYear, 'start_date' => $date->toDateString()];
            }
            $date = $date->addDay();
        }

        throw new \RuntimeException('Tanggal acuan Ramadhan tidak dapat ditentukan untuk tahun program '.$year.'.');
    }

    private function exceedsLimit(\DateInterval $age): bool
    {
        return $age->y > self::MAX_YEARS || ($age->y === self::MAX_YEARS
            && ($age->m > self::MAX_MONTHS || ($age->m === self::MAX_MONTHS && $age->d > 0)));
    }

    private function earliestBirth(SantunanRamadhanAgeSetting $setting): CarbonImmutable
    {
        $reference = CarbonImmutable::parse($setting->tanggal_acuan)->startOfDay();
        $cutoff = $reference->subYearsNoOverflow(self::MAX_YEARS)->subMonthsNoOverflow(self::MAX_MONTHS);
        // Align the SQL/browser date boundary with DateInterval at month ends and leap days.
        while ($this->exceedsLimit($cutoff->diff($reference))) { $cutoff = $cutoff->addDay(); }
        while (! $this->exceedsLimit($cutoff->subDay()->diff($reference))) { $cutoff = $cutoff->subDay(); }

        return $cutoff;
    }

    public function bounds(SantunanRamadhanAgeSetting $setting): array
    {
        $reference = CarbonImmutable::parse($setting->tanggal_acuan)->startOfDay();
        $cutoff = $this->earliestBirth($setting);

        return ['reference_date' => $reference->toDateString(), 'earliest_birth_date' => $cutoff->toDateString(),
            'limit_label' => self::LIMIT_LABEL, 'manual_limits' => ['tahun' => self::MAX_YEARS,
                'bulan' => self::MAX_YEARS * 12 + self::MAX_MONTHS, 'hari' => (int) $cutoff->diffInDays($reference)]];
    }

    public function normalizeRegistration(array $data, SantunanRamadhanAgeSetting $setting): array
    {
        if (filled($data['tanggal_lahir'] ?? null)) {
            $birth = $this->birthDate($data['tanggal_lahir']);
            $reference = CarbonImmutable::parse($setting->tanggal_acuan)->startOfDay();
            if (! $birth || $birth->greaterThan($reference)) {
                throw ValidationException::withMessages(['tanggal_lahir' => 'Tanggal lahir harus valid dan tidak melewati tanggal acuan program.']);
            }
            $diff = $birth->diff($reference);
            [$data['umur'], $data['umur_satuan']] = $diff->y > 0 ? [$diff->y, 'tahun']
                : ($diff->m > 0 ? [$diff->m, 'bulan'] : [$diff->d, 'hari']);

            return $data;
        }
        $unit = $data['umur_satuan'] ?? '';
        $age = $data['umur'] ?? null;
        if (! in_array($unit, ['tahun', 'bulan', 'hari'], true) || filter_var($age, FILTER_VALIDATE_INT) === false
            || (int) $age < 0 || (int) $age > 4294967295) {
            throw ValidationException::withMessages(['umur' => 'Isi tanggal lahir atau umur bilangan bulat nonnegatif dan satuan yang valid.']);
        }
        // Approximate manual age never establishes coupon eligibility or a synthetic birth date.
        return $data;
    }
}
