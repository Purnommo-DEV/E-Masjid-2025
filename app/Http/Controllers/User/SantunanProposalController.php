<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\SantunanParticipation;
use App\Models\SantunanProposal;
use App\Services\SantunanAgeValidationService;
use App\Services\SantunanProgramYearService;
use App\Services\SantunanProposalExportService;
use App\Services\SantunanProposalService;
use App\Support\SantunanParticipantRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class SantunanProposalController extends Controller
{
    private function ready(): void { abort_unless(Schema::hasTable('santunan_proposals'), 503, 'Migration santunan_proposals belum dijalankan.'); }

    public function page(SantunanProgramYearService $years, SantunanAgeValidationService $ages)
    {
        $activeYear = $years->activeYear();
        $yearOptions = $years->availableYears();
        $ageBounds = $ages->bounds($ages->settingForYear($activeYear));
        $sourceOptions = app(\App\Services\SantunanSourceInformationService::class)->grouped($activeYear, false)->pluck('nama')->all();
        $ready = Schema::hasTable('santunan_proposals');
        if ($ready) { $yearOptions = collect($yearOptions)->merge(SantunanProposal::distinct()->pluck('tahun_program'))->unique()->sortDesc()->values()->all(); }

        return view('masjid.'.masjid().'.guest.pendaftaran.proposals', compact('activeYear', 'yearOptions', 'ageBounds', 'ready', 'sourceOptions'));
    }

    private function filters(Request $request): array
    {
        $this->ready();
        $filters = $request->validate([
            'tahun' => ['nullable', 'integer', 'between:2000,2100'],
            'kategori' => ['nullable', Rule::in(SantunanParticipation::CATEGORIES)],
            'sumber_informasi' => ['nullable', 'string', 'max:255'], 'rt' => ['nullable', 'string', 'max:5'], 'rw' => ['nullable', 'string', 'max:5'],
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'status_usia' => ['nullable', Rule::in([SantunanAgeValidationService::ELIGIBLE, SantunanAgeValidationService::OVER_LIMIT, SantunanAgeValidationService::NEEDS_VERIFICATION])],
            'search' => ['nullable', 'string', 'max:150'],
        ]);
        $filters['tahun'] = (int) ($filters['tahun'] ?? app(SantunanProgramYearService::class)->activeYear());

        return $filters;
    }

    public function data(Request $request, SantunanProposalService $service, SantunanAgeValidationService $ages)
    {
        $filters = $this->filters($request);
        $paging = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', Rule::in([10, 20, 50, 100])],
            'sort' => ['nullable', Rule::in(['nama_lengkap', 'created_at', 'status', 'sumber_informasi'])], 'direction' => ['nullable', Rule::in(['asc', 'desc'])]]);
        $query = $service->query($filters);
        $records = $query->orderBy($paging['sort'] ?? 'created_at', $paging['direction'] ?? 'desc')->orderBy('id')
            ->paginate((int) ($paging['per_page'] ?? 20));
        $setting = $ages->settingForYear($filters['tahun']);
        $records->getCollection()->transform(fn ($record) => $this->present($record, $ages, $setting));
        $summaryFilters = $filters; unset($summaryFilters['status']);
        $summary = $service->query($summaryFilters)->selectRaw("COUNT(*) AS total, COALESCE(SUM(status = 'pending'),0) AS pending, COALESCE(SUM(status = 'approved'),0) AS approved, COALESCE(SUM(status = 'rejected'),0) AS rejected")->toBase()->first();

        return response()->json(['records' => $records, 'summary' => $summary,
            'sources' => SantunanProposal::where('tahun_program', $filters['tahun'])->distinct()->orderBy('sumber_informasi')->pluck('sumber_informasi')]);
    }

    private function present(SantunanProposal $proposal, SantunanAgeValidationService $ages, $setting = null): array
    {
        $setting ??= $ages->settingForYear($proposal->tahun_program);

        return array_merge($proposal->toArray(), ['tanggal_lahir' => $proposal->tanggal_lahir?->toDateString(),
            'age' => $ages->evaluate($proposal, $setting), 'age_bounds' => $ages->bounds($setting)]);
    }

    private function input(Request $request, int $year, SantunanProposalService $service): array
    {
        $rules = SantunanParticipantRules::forYear($year); unset($rules['person_id']);
        $rules += ['nama_pengusul' => ['required', 'string', 'min:2', 'max:150'], 'catatan_usulan' => ['nullable', 'string', 'max:2000']];

        return $service->normalized($request->validate($rules));
    }

    public function store(Request $request, SantunanProposalService $service, SantunanProgramYearService $years)
    {
        $this->ready();
        $year = $years->registrationYear($request);
        $request->mergeIfMissing(['tahun_program' => $year]);
        $proposal = SantunanProposal::create($this->input($request, $year, $service));

        return response()->json(['message' => 'Usulan tersimpan sebagai Menunggu Persetujuan.', 'id' => $proposal->id], 201);
    }

    public function show(int $id, SantunanAgeValidationService $ages)
    {
        $this->ready();

        return response()->json($this->present(SantunanProposal::findOrFail($id), $ages));
    }

    public function update(Request $request, int $id, SantunanProposalService $service)
    {
        $this->ready();
        $proposal = SantunanProposal::findOrFail($id);
        $version = $request->validate(['revision' => ['required', 'integer', 'min:0']]);
        $service->update($id, (int) $version['revision'], $this->input($request, $proposal->tahun_program, $service));

        return response()->json(['message' => 'Usulan diperbarui.']);
    }

    public function destroy(Request $request, int $id, SantunanProposalService $service)
    {
        $this->ready();
        $version = $request->validate(['revision' => ['required', 'integer', 'min:0']]);
        $service->delete($id, (int) $version['revision']);

        return response()->json(['message' => 'Usulan pending dihapus.']);
    }

    private function selection(Request $request): array
    {
        $this->ready();
        return $request->validate(['ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'versions' => ['required', 'array'], 'versions.*' => ['required', 'integer', 'min:0']]);
    }

    public function review(Request $request, SantunanProposalService $service)
    {
        $selection = $this->selection($request);

        return response()->json(['review' => $service->review($selection['ids'], $selection['versions'])]);
    }

    public function decide(Request $request, SantunanProposalService $service)
    {
        $selection = $this->selection($request);
        $data = $request->validate(['action' => ['required', Rule::in(['approved', 'rejected'])],
            'reason' => ['required_if:action,rejected', 'nullable', 'string', 'min:3', 'max:2000'],
            'choices' => ['nullable', 'array'], 'choices.*' => ['required', 'uuid']]);
        $result = $service->decide($selection['ids'], $selection['versions'], $data['action'], $data['reason'] ?? null, $data['choices'] ?? [], $request->ip());

        return response()->json(['message' => $result['processed'].' usulan diproses; '.$result['already_processed'].' sudah diproses sebelumnya.', 'result' => $result]);
    }

    public function export(Request $request, SantunanProposalExportService $exporter)
    {
        $filters = $this->filters($request);
        $book = $exporter->create($filters);

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output'); $book->disconnectWorksheets();
        }, 'Data-Usulan-Santunan-'.$filters['tahun'].'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
