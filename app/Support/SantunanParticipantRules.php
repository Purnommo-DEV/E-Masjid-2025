<?php

namespace App\Support;

use App\Models\SantunanParticipation;
use Illuminate\Validation\Rule;

class SantunanParticipantRules
{
    public static function forYear(?int $fixedYear = null): array
    {
        $yearRules = ['required', 'integer', 'min:2000', 'max:2100'];
        if ($fixedYear !== null) { $yearRules[] = Rule::in([$fixedYear]); }

        return [
            'person_id' => ['nullable', 'uuid', 'exists:santunan_persons,id'],
            'tahun_program' => $yearRules,
            'kategori' => ['required', Rule::in(SantunanParticipation::CATEGORIES)],
            'nama_lengkap' => ['required', 'string', 'min:3', 'max:150'],
            'nama_panggilan' => ['nullable', 'string', 'max:60'],
            'sumber_informasi' => ['required', 'string', 'min:2', 'max:255'],
            'source_id' => ['nullable', 'integer', 'min:1'],
            'tanggal_lahir' => ['nullable', 'date'],
            'umur' => ['nullable', 'integer', 'min:0'],
            'umur_satuan' => ['nullable', Rule::in(['tahun', 'bulan', 'hari'])],
            'jenis_kelamin' => ['required', Rule::in(['L', 'P'])],
            'alamat' => ['required', 'string', 'min:2', 'max:255'],
            'rt' => ['nullable', 'string', 'max:5'],
            'rw' => ['nullable', 'string', 'max:5'],
            'nama_rt' => ['nullable', 'string', 'max:150'],
            'no_wa' => ['nullable', 'regex:/^08[0-9]{8,12}$/'],
            'nama_orang_tua' => ['required', 'string', 'min:2', 'max:255'],
            'pekerjaan_orang_tua' => ['nullable', 'string', 'max:255'],
            'catatan_tambahan' => ['nullable', 'string', 'max:500'],
        ];
    }
}
