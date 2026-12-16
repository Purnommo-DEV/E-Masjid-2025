<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SantunanProgramYearService
{
    public function availableYears(): array
    {
        return collect(config('santunan.available_years', []))->filter(fn ($year) => filter_var($year, FILTER_VALIDATE_INT) !== false)
            ->map(fn ($year) => (int) $year)->filter(fn ($year) => $year >= 2000 && $year <= 2100)
            ->unique()->sortDesc()->values()->all();
    }

    public function activeYear(): int
    {
        // Existing page convention: the newest configured available program is active.
        // Never infer a registration program from timestamps or existing participant data.
        $year = $this->availableYears()[0] ?? null;
        if ($year === null) {
            throw ValidationException::withMessages(['tahun_program' => 'Tahun Program Aktif belum tersedia dalam konfigurasi santunan.']);
        }

        return $year;
    }

    public function registrationYear(Request $request): int
    {
        $year = $this->activeYear();
        $request->validate(['tahun_program' => ['sometimes', 'required', 'integer', Rule::in([$year])]],
            ['tahun_program.in' => "Pendaftaran baru hanya tersedia untuk Tahun Program Aktif {$year}. Muat ulang formulir."]);

        return $year;
    }
}
