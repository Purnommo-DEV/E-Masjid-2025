<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\SantunanParticipation;
use App\Models\SantunanPerson;
use App\Services\SantunanAgeValidationService;
use App\Services\SantunanIdentityMatcher;
use App\Services\SantunanParticipationQueryService;
use App\Services\SantunanProgramYearService;
use App\Services\SantunanSourceInformationService;
use App\Services\SantunanVerificationService;
use Carbon\Carbon;
use Edgaras\StrSim\JaroWinkler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;

class PendaftaranYatimDhuafaController extends Controller
{
    public function indexPublik(Request $request)
    {
        $selectedYear = $this->selectedYear($request);
        $yearOptions = $this->yearOptions($selectedYear, true);
        $filterOptions = $this->filterOptionValues($selectedYear);
        $sumberList = $filterOptions['sources'];
        $rtList = $filterOptions['rts'];
        $rwList = $filterOptions['rws'];
        $categoryList = $filterOptions['categories'];
        $registrationOpen = (bool) config('santunan.registration_open', true);
        $registrationYear = $this->activeYear();
        $ageSetting = app(SantunanAgeValidationService::class)->settingForYear($selectedYear);

        return view('masjid.'.masjid().'.guest.pendaftaran.show', compact(
            'selectedYear', 'yearOptions', 'sumberList', 'rtList', 'rwList', 'categoryList', 'registrationOpen', 'ageSetting', 'registrationYear'
        ));
    }

    public function updateAgeSetting(Request $request, SantunanAgeValidationService $ages): JsonResponse
    {
        $validated = $request->validate([
            'tahun_program' => ['required', 'integer', Rule::in($this->availableYears())],
            'tanggal_acuan' => [
                'required', 'date_format:Y-m-d',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    if ((int) substr((string) $value, 0, 4) !== $request->integer('tahun_program')) {
                        $fail('Tanggal acuan harus berada pada tahun program yang dipilih.');
                    }
                },
            ],
        ]);
        $setting = $ages->updateReferenceDate(
            (int) $validated['tahun_program'],
            $validated['tanggal_acuan'],
            $request->user(),
            $request->ip(),
            $request->userAgent(),
        );

        return response()->json([
            'success' => true,
            'message' => 'Tanggal acuan berhasil disimpan.',
            'setting' => $this->ageSettingPayload($setting),
            'summary' => $this->ageStatisticsForFilters(['tahun' => (int) $validated['tahun_program']], $ages),
        ]);
    }

    public function ageSummary(Request $request, SantunanAgeValidationService $ages): JsonResponse
    {
        $filters = $this->validatedPublicFilters($request);
        $year = (int) $filters['tahun'];
        $setting = $ages->settingForYear($year);

        return response()->json([
            'success' => true,
            'setting' => $this->ageSettingPayload($setting),
            'summary' => $this->ageStatisticsForFilters($filters, $ages),
            'filter_context' => $filters['kategori'] ?? null,
        ]);
    }

    public function ageStatisticsDetails(Request $request, SantunanAgeValidationService $ages): JsonResponse
    {
        $filters = $this->validatedPublicFilters($request);
        $selection = $request->validate([
            'stat_category' => ['nullable', Rule::in(SantunanAgeValidationService::CATEGORIES)],
            'stat_status' => ['nullable', Rule::in([
                SantunanAgeValidationService::ELIGIBLE,
                SantunanAgeValidationService::OVER_LIMIT,
                SantunanAgeValidationService::NEEDS_VERIFICATION,
            ])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $setting = $ages->settingForYear((int) $filters['tahun']);
        $query = $this->applyPublicFilters($this->participationQuery(), $filters);

        if (($selection['stat_category'] ?? null) && ($filters['kategori'] ?? null) && $selection['stat_category'] !== $filters['kategori']) {
            $query->whereRaw('1 = 0');
        } elseif ($selection['stat_category'] ?? null) {
            $query->where('santunan_participations.kategori', $selection['stat_category']);
        }

        if (($selection['stat_status'] ?? null) && ($filters['status_usia'] ?? null) && $selection['stat_status'] !== $filters['status_usia']) {
            $query->whereRaw('1 = 0');
        } elseif (($selection['stat_status'] ?? null) && ! ($filters['status_usia'] ?? null)) {
            $ages->applyStatusFilter($query, $selection['stat_status'], $setting);
        }

        $paginator = $query->orderByRaw('LOWER(santunan_persons.nama_lengkap)')
            ->orderBy('santunan_participations.id')->paginate(25);
        $rows = collect($paginator->items())->map(function ($row) use ($ages, $setting): array {
            $validation = $ages->evaluate($row, $setting);

            return [
                'id' => $row->id,
                'nama_lengkap' => $row->nama_lengkap,
                'kategori' => $row->kategori,
                'kategori_label' => $this->categoryLabel($row->kategori),
                'jenis_kelamin' => $row->jenis_kelamin === 'L' ? 'Laki-laki' : ($row->jenis_kelamin === 'P' ? 'Perempuan' : '-'),
                'tanggal_lahir' => $row->tanggal_lahir?->format('d/m/Y') ?? '-',
                'umur' => $validation['age'] ?? '-',
                'status' => $validation['status'],
                'status_label' => $validation['label'],
                'rt_rw' => filled($row->rt) || filled($row->rw) ? 'RT '.($row->rt ?: '-').' / RW '.($row->rw ?: '-') : '-',
                'pic' => $row->nama_rt ?: '-',
                'sumber_informasi' => $row->sumber_informasi ?: '-',
            ];
        });

        return response()->json([
            'success' => true,
            'setting' => $this->ageSettingPayload($setting),
            'data' => $rows,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function index(Request $request)
    {
        $view = config('santunan.registration_open', true) ? 'index' : 'indexClose';
        $selectedYear = $this->activeYear();
        $yearOptions = [$selectedYear];
        $ageSetting = app(SantunanAgeValidationService::class)->settingForYear($selectedYear);

        return view('masjid.'.masjid().'.guest.pendaftaran.'.$view, compact('selectedYear', 'yearOptions', 'ageSetting'));
    }

    public function filterOptions(Request $request): JsonResponse
    {
        $validated = $request->validate(['tahun' => ['required', 'integer', Rule::in($this->availableYears())]]);

        return response()->json(['success' => true] + $this->filterOptionValues((int) $validated['tahun']));
    }

    public function sourceInformationList(Request $request, SantunanSourceInformationService $sources): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', Rule::in($this->availableYears())],
            'scope' => ['nullable', Rule::in(['year', 'all'])],
        ]);
        $allYears = ($validated['scope'] ?? 'year') === 'all';
        $items = $sources->grouped((int) $validated['tahun'], $allYears);

        return response()->json([
            'success' => true,
            'scope' => $allYears ? 'all' : 'year',
            'tahun' => (int) $validated['tahun'],
            'total_unique' => $items->count(),
            'total_recipients' => $items->sum('jumlah'),
            'items' => $items,
        ]);
    }

    public function renameSourceInformation(Request $request, SantunanSourceInformationService $sources): JsonResponse
    {
        $validated = $request->validate([
            'tahun_program' => ['required', 'integer', Rule::in($this->availableYears())],
            'scope' => ['required', Rule::in(['year', 'all'])],
            'nama_lama' => ['required', 'string', 'max:255'],
            'nama_baru' => ['required', 'string', 'min:2', 'max:255'],
        ]);
        $allYears = $validated['scope'] === 'all';
        $oldName = $sources->normalize($validated['nama_lama']);
        $newName = $sources->normalize($validated['nama_baru']);
        $affected = $sources->rename(
            $oldName,
            $newName,
            (int) $validated['tahun_program'],
            $allYears,
            $request->user(),
            $request->ip(),
            $request->userAgent(),
        );

        return response()->json([
            'success' => true,
            'affected' => $affected,
            'old_name' => $oldName,
            'new_name' => $newName,
            'message' => "Nama Sumber Informasi berhasil diperbarui pada {$affected} data penerima.",
        ]);
    }

    public function yearCandidates(Request $request): JsonResponse
    {
        $validated = $request->validate(['tahun' => ['required', 'integer', 'min:2000', 'max:2100']]);
        $records = $this->participationQuery()
            ->forYear((int) $validated['tahun'])
            ->orderBy('santunan_persons.nama_lengkap')
            ->get()
            ->map(fn (SantunanParticipation $row) => [
                'id' => $row->id,
                'person_id' => $row->person_id,
                'nama_lengkap' => $row->nama_lengkap,
                'kategori' => $row->kategori,
                'sumber_informasi' => $row->sumber_informasi,
                'rt' => $row->rt,
                'rw' => $row->rw,
            ]);

        return response()->json(['success' => true, 'records' => $records]);
    }

    public function startYear(Request $request): JsonResponse
    {
        $activeYear = $this->activeYear();
        $validated = $request->validate([
            'source_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'target_year' => ['required', 'integer', 'min:2000', 'max:2100', 'gt:source_year', Rule::in([$activeYear])],
            'participation_ids' => ['required', 'array', 'min:1'],
            'participation_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $sourceYear = (int) $validated['source_year'];
        $targetYear = (int) $validated['target_year'];
        $ids = collect($validated['participation_ids'])->map(fn ($id) => (int) $id)->values();

        $result = DB::transaction(function () use ($sourceYear, $targetYear, $ids): array {
            $records = SantunanParticipation::query()
                ->with('person')
                ->where('tahun_program', $sourceYear)
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get();

            if ($records->count() !== $ids->count()) {
                throw ValidationException::withMessages([
                    'participation_ids' => 'Pilihan peserta tidak valid atau bukan berasal dari tahun sumber.',
                ]);
            }

            $created = 0;
            $alreadyExists = 0;
            $ages = app(SantunanAgeValidationService::class);
            $ageSetting = $ages->settingForYear($targetYear);

            foreach ($records as $record) {
                if (SantunanParticipation::query()->where('person_id', $record->person_id)->where('tahun_program', $targetYear)->exists()) {
                    $alreadyExists++;

                    continue;
                }

                $copy = $record->replicate(['legacy_registration_id', 'verified_at', 'verified_by']);
                $normalizedAge = $ages->normalizeRegistration([
                    'kategori' => $record->kategori, 'tanggal_lahir' => $record->tanggal_lahir?->toDateString(),
                    'umur' => $record->umur, 'umur_satuan' => $record->umur_satuan,
                ], $ageSetting);
                $copy->umur = $normalizedAge['umur'];
                $copy->umur_satuan = $normalizedAge['umur_satuan'];
                $copy->tahun_program = $targetYear;
                $copy->legacy_registration_id = null;
                $copy->status = 'baru';
                $copy->save();
                $created++;
            }

            return compact('created', 'alreadyExists');
        });

        return response()->json([
            'success' => true,
            'message' => "{$result['created']} participation {$targetYear} dibuat tanpa mengubah {$sourceYear}.",
        ] + $result);
    }

    public function dataTable(Request $request)
    {
        $ages = app(SantunanAgeValidationService::class);
        $filters = $this->validatedPublicFilters($request);
        $query = app(SantunanParticipationQueryService::class)->withRegistrationYear(
            $this->applyPublicFilters($this->participationQuery(), $filters)
        );
        $setting = $ages->settingForYear($filters['tahun']);

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('kategori_display', fn ($row) => $this->categoryBadge($row->kategori))
            ->addColumn('jenis_kelamin_display', fn ($row) => $row->jenis_kelamin === 'L' ? 'Laki-laki' : 'Perempuan')
            ->addColumn('tanggal_lahir_formatted', fn ($row) => $row->tanggal_lahir ? Carbon::parse($row->tanggal_lahir)->format('d/m/Y') : '-')
            ->addColumn('umur_display', fn ($row) => $ages->evaluate($row, $setting)['age'] ?? $this->formatUmur($row))
            ->addColumn('status_usia', fn ($row) => $ages->evaluate($row, $setting)['status'])
            ->addColumn('is_verified', fn ($row) => $row->verified_at !== null)
            ->addColumn('status_usia_display', fn ($row) => $this->ageStatusBadge($ages->evaluate($row, $setting)))
            ->editColumn('rt', fn ($row) => $row->rt ?: '-')
            ->editColumn('rw', fn ($row) => $row->rw ?: '-')
            ->editColumn('nama_rt', fn ($row) => $row->nama_rt ?: '-')
            ->editColumn('no_wa', fn ($row) => $row->no_wa ?: '-')
            ->editColumn('nama_panggilan', fn ($row) => $row->nama_panggilan ?: '-')
            ->editColumn('pekerjaan_orang_tua', fn ($row) => $row->pekerjaan_orang_tua ?: '-')
            ->editColumn('catatan_tambahan', fn ($row) => $row->catatan_tambahan ?: '-')
            ->rawColumns(['kategori_display', 'status_usia_display'])
            ->make(true);
    }

    public function groupedData(Request $request): JsonResponse
    {
        $ages = app(SantunanAgeValidationService::class);
        $filters = $this->validatedPublicFilters($request);
        $setting = $ages->settingForYear($filters['tahun']);
        $records = app(SantunanParticipationQueryService::class)->withRegistrationYear(
            $this->applyPublicFilters($this->participationQuery(), $filters)
        )
            ->orderByRaw("CASE WHEN santunan_participations.sumber_informasi IS NULL OR santunan_participations.sumber_informasi = '' THEN 1 ELSE 0 END")
            ->orderBy('santunan_participations.sumber_informasi')
            ->orderByRaw("CASE santunan_participations.kategori WHEN 'dhuafa' THEN 1 WHEN 'yatim_dhuafa' THEN 2 ELSE 3 END")
            ->orderByRaw("CASE WHEN santunan_participations.rw IS NULL OR santunan_participations.rw = '' THEN 1 ELSE 0 END")
            ->orderBy('santunan_participations.rw')
            ->orderByRaw("CASE WHEN santunan_participations.rt IS NULL OR santunan_participations.rt = '' THEN 1 ELSE 0 END")
            ->orderBy('santunan_participations.rt')
            ->orderByRaw("CASE WHEN santunan_participations.nama_rt IS NULL OR santunan_participations.nama_rt = '' THEN 1 ELSE 0 END")
            ->orderBy('santunan_participations.nama_rt')
            ->orderBy('santunan_persons.nama_lengkap')
            ->get();

        return response()->json([
            'success' => true,
            'tahun' => $filters['tahun'],
            'total' => $records->count(),
            'groups' => $this->buildGroupedData($records, $ages, $setting),
        ]);
    }

    public function store(Request $request, SantunanIdentityMatcher $matcher): JsonResponse
    {
        if (! config('santunan.registration_open', true)) {
            return response()->json(['success' => false, 'message' => 'Pendaftaran Santunan Ramadhan sedang ditutup.'], 422);
        }

        $year = app(SantunanProgramYearService::class)->registrationYear($request);
        $data = Validator::make(array_replace($request->all(), ['tahun_program' => $year]), $this->registrationRules($year))->validate();
        $this->normalizeRegionFields($data);
        $this->normalizeAge($data);
        $match = $matcher->match($data);

        if ($match['status'] === 'ambiguous') {
            return response()->json([
                'success' => false,
                'message' => 'Identitas memiliki kandidat yang perlu diperiksa. Data tidak disimpan.',
                'errors' => ['identity' => ['Identitas ambigu dan tidak boleh digabung otomatis.']],
                'review' => $match['candidates'],
            ], 422);
        }

        $person = DB::transaction(function () use ($data, $match, $request): SantunanPerson {
            $person = $match['person'] ?: SantunanPerson::query()->create($this->personData($data));

            if (SantunanParticipation::query()->where('person_id', $person->id)->where('tahun_program', $data['tahun_program'])->exists()) {
                throw ValidationException::withMessages([
                    'identity' => "Orang ini sudah terdaftar pada tahun {$data['tahun_program']}.",
                ]);
            }

            SantunanParticipation::query()->create($this->participationData($data, $person->id, $request->ip()));

            return $person;
        });

        return response()->json([
            'success' => true,
            'message' => 'Pendaftaran berhasil dikirim. Terima kasih!',
            'person_id' => $person->id,
            'identity_reused' => $match['status'] === 'matched',
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $participation = SantunanParticipation::query()->with('person')->findOrFail($id);
        $data = Validator::make($request->all(), $this->registrationRules($participation->tahun_program))->validate();
        $this->normalizeRegionFields($data);
        $this->normalizeAge($data);

        $years = app(SantunanVerificationService::class)->updateRecipient(
            $participation, $this->personData($data),
            $this->participationData($data, $participation->person_id, $participation->ip_address), $request->user(),
        );

        return response()->json(['success' => true, 'reset_years' => $years, 'message' => "Data {$participation->tahun_program} berhasil diperbarui".($years ? '. Verifikasi direset pada tahun '.implode(', ', $years).'.' : '')]);
    }

    public function edit(int $id): JsonResponse
    {
        $record = $this->participationQuery()->where('santunan_participations.id', $id)->firstOrFail();

        return response()->json(array_merge($record->toArray(), [
            'tanggal_lahir' => $record->tanggal_lahir?->format('Y-m-d'),
            'age_bounds' => app(SantunanAgeValidationService::class)->bounds(app(SantunanAgeValidationService::class)->settingForYear($record->tahun_program)),
            'verified_years' => SantunanParticipation::where('person_id', $record->person_id)->whereNotNull('verified_at')->orderBy('tahun_program')->pluck('tahun_program'),
        ]));
    }

    public function detail(int $id): JsonResponse
    {
        $record = $this->participationQuery()->where('santunan_participations.id', $id)->firstOrFail();

        return response()->json(array_merge($record->toArray(), ['tanggal_lahir' => $record->tanggal_lahir?->format('Y-m-d')]));
    }

    public function verification(Request $request, SantunanVerificationService $service): JsonResponse
    {
        $data = $request->validate([
            'tahun_program' => ['required', 'integer', 'min:2000', 'max:2100'],
            'ids' => ['required', 'array', 'min:1', 'max:'.SantunanVerificationService::MAX_RECORDS],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'verified' => ['required', 'boolean'],
        ]);
        $changed = $service->setVerification($data['ids'], (int) $data['tahun_program'], (bool) $data['verified'], $request->user());

        return response()->json(['success' => true, 'changed' => $changed, 'message' => "{$changed} data berhasil diperbarui."]);
    }

    public function verificationSummary(Request $request): JsonResponse
    {
        $filters = $this->validatedPublicFilters($request);
        unset($filters['verification']);
        $counts = $this->applyPublicFilters($this->participationQuery(), $filters)->reorder()
            ->select([])->selectRaw('COUNT(*) AS total, COALESCE(SUM(santunan_participations.verified_at IS NOT NULL), 0) AS verified')->toBase()->first();

        return response()->json(['total' => (int) $counts->total, 'verified' => (int) $counts->verified, 'unverified' => (int) $counts->total - (int) $counts->verified]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['tahun_program' => ['required', 'integer', 'min:2000', 'max:2100']]);
        $participation = SantunanParticipation::query()->findOrFail($id);

        if ((int) $participation->tahun_program !== (int) $validated['tahun_program']) {
            throw ValidationException::withMessages(['tahun_program' => 'Participation bukan berasal dari tahun yang sedang dipilih.']);
        }

        $participation->delete();

        return response()->json(['success' => true, 'message' => 'Participation tahun terpilih berhasil dihapus. Master person dan histori tahun lain tetap ada.']);
    }

    public function scanDuplikat(Request $request): JsonResponse
    {
        $validated = $request->validate(['tahun' => ['required', 'integer', 'min:2000', 'max:2100']]);
        $tahun = (int) $validated['tahun'];
        $records = $this->participationQuery()->forYear($tahun)->get()->values();
        $pairs = collect();

        foreach ($records as $leftIndex => $left) {
            foreach ($records->slice($leftIndex + 1) as $right) {
                $leftKey = strtolower(trim($left->nama_lengkap.' '.$left->nama_orang_tua));
                $rightKey = strtolower(trim($right->nama_lengkap.' '.$right->nama_orang_tua));

                if (min(strlen($leftKey), strlen($rightKey)) < 8) {
                    continue;
                }

                $similarity = JaroWinkler::similarity($leftKey, $rightKey) * 100;
                if ($similarity < 80) {
                    continue;
                }

                $pairs->push([
                    'id_a' => $left->id, 'nama_a' => $left->nama_lengkap, 'ortu_a' => $left->nama_orang_tua ?: '-',
                    'umur_a' => $this->formatUmur($left), 'tahun_a' => $left->tahun_program,
                    'alamat_a' => str($left->alamat ?: '-')->limit(45)->toString(),
                    'id_b' => $right->id, 'nama_b' => $right->nama_lengkap, 'ortu_b' => $right->nama_orang_tua ?: '-',
                    'umur_b' => $this->formatUmur($right), 'tahun_b' => $right->tahun_program,
                    'alamat_b' => str($right->alamat ?: '-')->limit(45)->toString(),
                    'similarity' => round($similarity, 1),
                ]);
            }
        }

        $pairs = $pairs->sortByDesc('similarity')->take(30)->values();

        return response()->json([
            'success' => true, 'pairs' => $pairs, 'total' => $pairs->count(), 'tahun' => $tahun,
            'message' => $pairs->isEmpty() ? "Tidak ditemukan pasangan dengan kemiripan tinggi di tahun {$tahun}" : null,
        ]);
    }

    private function participationQuery(): Builder
    {
        return app(SantunanParticipationQueryService::class)->query();
    }

    private function validatedPublicFilters(Request $request): array
    {
        $filters = $request->validate([
            'tahun' => ['nullable', 'integer', Rule::in($this->availableYears())],
            'sumber_informasi' => ['nullable', 'string', 'max:255'],
            'source_id' => ['nullable', 'integer', 'min:1'],
            'kategori' => ['nullable', Rule::in(SantunanParticipation::CATEGORIES)],
            'rt' => ['nullable', 'string', 'max:5'],
            'rw' => ['nullable', 'string', 'max:5'],
            'verification' => ['nullable', Rule::in(['verified', 'unverified'])],
            'search' => ['nullable', 'string', 'max:150'],
            'umur_value' => ['nullable', 'integer', 'min:0'],
            'umur_satuan' => ['nullable', Rule::in(['tahun', 'bulan', 'hari'])],
            'jenis_kelamin' => ['nullable', Rule::in(['L', 'P'])],
            'status_usia' => ['nullable', Rule::in([
                SantunanAgeValidationService::ELIGIBLE,
                SantunanAgeValidationService::OVER_LIMIT,
                SantunanAgeValidationService::NEEDS_VERIFICATION,
            ])],
        ]);
        $filters['tahun'] = (int) ($filters['tahun'] ?? $this->activeYear());

        return $filters;
    }

    private function applyPublicFilters(Builder $query, array $filters): Builder
    {
        $ages = app(SantunanAgeValidationService::class);

        return app(SantunanParticipationQueryService::class)->apply(
            $query,
            $filters,
            $ages->settingForYear((int) $filters['tahun']),
        );
    }

    private function filterOptionValues(int $year): array
    {
        $query = SantunanParticipation::query()->forYear($year);

        return [
            'sources' => app(\App\Services\SantunanSourceInformationService::class)->grouped($year, false)->pluck('nama')->unique()->values()->all(),
            'categories' => (clone $query)->distinct()->pluck('kategori')->sortBy(fn ($value) => array_search($value, SantunanParticipation::CATEGORIES, true))->values()->all(),
            'rws' => (clone $query)->whereNotNull('rw')->where('rw', '!=', '')->distinct()->orderBy('rw')->pluck('rw')->all(),
            'rts' => (clone $query)->whereNotNull('rt')->where('rt', '!=', '')->distinct()->orderBy('rt')->pluck('rt')->all(),
        ];
    }

    private function selectedYear(Request $request): int
    {
        $year = $request->integer('tahun');
        $available = $this->availableYears();

        return in_array($year, $available, true) ? $year : ($available[0] ?? $this->activeYear());
    }

    private function activeYear(): int
    {
        return app(SantunanProgramYearService::class)->activeYear();
    }

    private function yearOptions(int $selectedYear, bool $includeNextYear = false): array
    {
        return collect($this->availableYears())->push($selectedYear)->unique()->sortDesc()->values()->all();
    }

    private function availableYears(): array
    {
        return app(SantunanProgramYearService::class)->availableYears();
    }

    private function registrationRules(?int $fixedYear = null): array
    {
        $yearRules = ['required', 'integer', 'min:2000', 'max:2100'];
        if ($fixedYear !== null) {
            $yearRules[] = Rule::in([$fixedYear]);
        }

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

    private function normalizeAge(array &$data): void
    {
        $ages = app(SantunanAgeValidationService::class);
        $data = $ages->normalizeRegistration($data, $ages->settingForYear((int) $data['tahun_program']));
    }

    private function personData(array $data): array
    {
        return collect($data)->only(['nama_lengkap', 'nama_panggilan', 'tanggal_lahir', 'jenis_kelamin'])->all();
    }

    private function participationData(array $data, string $personId, ?string $ipAddress): array
    {
        return collect($data)->only([
            'tahun_program', 'kategori', 'sumber_informasi', 'source_id', 'umur', 'umur_satuan', 'alamat', 'rt', 'rw',
            'nama_rt', 'nama_orang_tua', 'pekerjaan_orang_tua', 'no_wa', 'catatan_tambahan',
        ])->all() + ['person_id' => $personId, 'ip_address' => $ipAddress];
    }

    private function buildGroupedData(Collection $records, SantunanAgeValidationService $ages, $setting): array
    {
        return $records->groupBy(fn ($row) => $this->groupKey($row->sumber_informasi))->map(fn (Collection $sourceRecords) => [
            'label' => $this->groupLabel($sourceRecords->first()->sumber_informasi, 'Sumber belum diisi'),
            'total' => $sourceRecords->count(),
            'categories' => $sourceRecords->groupBy('kategori')->map(fn (Collection $categoryRecords) => [
                'label' => $this->categoryLabel($categoryRecords->first()->kategori),
                'total' => $categoryRecords->count(),
                'rws' => $categoryRecords->groupBy(fn ($row) => $this->groupKey($row->rw))->map(fn (Collection $rwRecords) => [
                    'label' => $this->groupLabel($rwRecords->first()->rw, 'Belum diisi'),
                    'total' => $rwRecords->count(),
                    'rts' => $rwRecords->groupBy(fn ($row) => $this->groupKey($row->rt))->map(fn (Collection $rtRecords) => [
                        'label' => $this->groupLabel($rtRecords->first()->rt, 'Belum diisi'),
                        'total' => $rtRecords->count(),
                        'coordinators' => $rtRecords->groupBy(fn ($row) => $this->groupKey($row->nama_rt))->map(fn (Collection $coordinatorRecords) => [
                            'label' => $this->groupLabel($coordinatorRecords->first()->nama_rt),
                            'total' => $coordinatorRecords->count(),
                            'recipients' => $coordinatorRecords->values()->map(fn ($row) => [
                                'id' => $row->id, 'nama_lengkap' => $row->nama_lengkap, 'nama_panggilan' => $row->nama_panggilan,
                                'tahun_terdaftar' => $row->tahun_terdaftar,
                                'jenis_kelamin' => $row->jenis_kelamin, 'tanggal_lahir' => $row->tanggal_lahir?->format('d/m/Y'),
                                'umur' => $ages->evaluate($row, $setting)['age'] ?? $this->formatUmur($row),
                                'kategori' => $row->kategori,
                                'is_verified' => $row->verified_at !== null,
                                'status_usia' => $ages->evaluate($row, $setting),
                                'nama_orang_tua' => $row->nama_orang_tua, 'alamat' => $row->alamat,
                            ])->all(),
                        ])->values()->all(),
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
        ])->values()->all();
    }

    private function categoryBadge(string $category): string
    {
        $label = $category === 'dhuafa' ? 'DHUAFA' : 'YATIM&nbsp;YANG&nbsp;DHUAFA';
        $color = $category === 'dhuafa' ? '#10b981' : '#06b6d4';

        return '<span style="display:inline-block;white-space:nowrap;background-color:'.$color.';color:#fff;padding:4px 12px;border-radius:9999px;font-size:12px;font-weight:700">'.$label.'</span>';
    }

    private function categoryLabel(string $category): string
    {
        return $category === 'dhuafa' ? 'DHUAFA' : 'YATIM YANG DHUAFA';
    }

    private function formatUmur($row): string
    {
        return $row->umur !== null && filled($row->umur_satuan) ? $row->umur.' '.ucfirst($row->umur_satuan) : '-';
    }

    private function ageStatusBadge(array $result): string
    {
        if (! $result['status']) {
            return '<span class="text-slate-400">Tidak berlaku</span>';
        }
        $classes = match ($result['status']) {
            SantunanAgeValidationService::ELIGIBLE => 'background:#dcfce7;color:#166534',
            SantunanAgeValidationService::OVER_LIMIT => 'background:#fee2e2;color:#991b1b',
            default => 'background:#fef3c7;color:#92400e',
        };

        return '<span style="display:inline-block;white-space:nowrap;padding:4px 10px;border-radius:9999px;font-size:12px;font-weight:700;'.$classes.'">'.e($result['label']).'</span>';
    }

    private function ageStatisticsForFilters(array $filters, SantunanAgeValidationService $ages): array
    {
        $setting = $ages->settingForYear((int) $filters['tahun']);
        $records = $this->applyPublicFilters($this->participationQuery(), $filters)
            ->whereIn('santunan_participations.kategori', SantunanAgeValidationService::CATEGORIES)->get();
        $summarize = function (Collection $items) use ($ages, $setting): array {
            $counts = $items->countBy(fn ($row) => $ages->evaluate($row, $setting)['status']);

            return [
                'total' => $items->count(),
                'memenuhi_batas_umur' => $counts->get(SantunanAgeValidationService::ELIGIBLE, 0),
                'melebihi_batas_umur' => $counts->get(SantunanAgeValidationService::OVER_LIMIT, 0),
                'perlu_verifikasi' => $counts->get(SantunanAgeValidationService::NEEDS_VERIFICATION, 0),
            ];
        };

        return [
            'combined' => $summarize($records),
            'dhuafa' => $summarize($records->where('kategori', 'dhuafa')),
            'yatim_dhuafa' => $summarize($records->where('kategori', 'yatim_dhuafa')),
        ];
    }

    private function ageSettingPayload($setting): array
    {
        return [
            'tahun_program' => $setting->tahun_program,
            'periode_ramadhan' => $setting->periode_ramadhan,
            'tanggal_acuan' => $setting->tanggal_acuan->toDateString(),
            'tanggal_acuan_display' => $setting->tanggal_acuan->format('d/m/Y'),
            'batas_usia' => SantunanAgeValidationService::LIMIT_LABEL,
            'age_bounds' => app(SantunanAgeValidationService::class)->bounds($setting),
            'configured' => $setting->exists,
        ];
    }

    private function groupKey(?string $value): string
    {
        return filled($value) ? $value : '__empty__';
    }

    private function groupLabel(?string $value, ?string $emptyLabel = null): ?string
    {
        return filled($value) ? $value : $emptyLabel;
    }

    private function normalizeRegionFields(array &$data): void
    {
        foreach (['rt', 'rw', 'nama_rt'] as $field) {
            $value = $data[$field] ?? null;
            $data[$field] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }
    }
}
