<?php

namespace App\Http\Controllers\FinancialV2;

use App\Domain\FinancialV2\DecimalAmount;
use App\Domain\FinancialV2\BeneficiaryDuplicateService;
use App\Domain\FinancialV2\BeneficiaryImportService;
use App\Domain\FinancialV2\DistributionService;
use App\Domain\FinancialV2\DistributionIdentityCorrectionService;
use App\Domain\FinancialV2\DistributionRealizationLinkService;
use App\Models\FinancialV2\AccountingEntity;
use App\Models\FinancialV2\Counterparty;
use App\Models\FinancialV2\Distribution;
use App\Models\FinancialV2\DistributionItem;
use App\Models\FinancialV2\Program;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

final class DistributionController
{
    public function __construct(
        private readonly DistributionService $service,
        private readonly DistributionIdentityCorrectionService $identityCorrections,
        private readonly DistributionRealizationLinkService $realizationLinks,
        private readonly BeneficiaryImportService $beneficiaryImport,
        private readonly BeneficiaryDuplicateService $beneficiaryDuplicates,
    ) {}

    private function context(Request $request): AccountingEntity
    {
        $request->validate(['entity' => 'required|uuid']);

        return AccountingEntity::where('status', 'active')->findOrFail($request->input('entity'));
    }

    private function people(Request $request, string $entityId)
    {
        $filters = $request->validate(['q' => 'nullable|string|max:240', 'status' => 'nullable|in:active,inactive,archived', 'beneficiary_type' => 'nullable|in:YATIM,DHUAFA,YATIM_DHUAFA,BELUM_DITENTUKAN', 'rt' => 'nullable|string|max:10', 'rw' => 'nullable|string|max:10', 'coordinator' => 'nullable|string|max:160']);

        return Counterparty::forEntity($entityId)->where('party_type', 'beneficiary')
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('display_name', 'like', '%'.$term.'%')->orWhere('contact_reference', 'like', '%'.$term.'%')->orWhere('rt', 'like', '%'.$term.'%')->orWhere('rw', 'like', '%'.$term.'%')))
            ->when($filters['status'] ?? null, fn ($q, $value) => $q->where('status', $value))
            ->when($filters['beneficiary_type'] ?? null, fn ($q, $value) => $q->where('beneficiary_type', $value))
            ->when($filters['rt'] ?? null, fn ($q, $value) => $q->where('rt', $value))
            ->when($filters['rw'] ?? null, fn ($q, $value) => $q->where('rw', $value))
            ->when($filters['coordinator'] ?? null, fn ($q, $value) => $q->where('rt_coordinator_name', 'like', '%'.$value.'%'))
            ->orderByRaw("CASE WHEN NULLIF(TRIM(rw), '') IS NULL THEN 1 ELSE 0 END")
            ->orderByRaw("LOWER(TRIM(COALESCE(rw, ''))) ASC")
            ->orderByRaw("CASE WHEN NULLIF(TRIM(rt), '') IS NULL THEN 1 ELSE 0 END")
            ->orderByRaw("LOWER(TRIM(COALESCE(rt, ''))) ASC")
            ->orderByRaw('LOWER(display_name) ASC')->orderBy('id');
    }

    public function beneficiaries(Request $request)
    {
        if (! $request->filled('entity')) {
            return $this->chooseEntity();
        }
        $entity = $this->context($request);
        $request->validate(['per_page' => 'nullable|in:10,20,100,all']);
        $perPage = (string) $request->input('per_page', '20');
        $query = $this->people($request, $entity->id);
        $groupTotals = (clone $query)->reorder()
            ->selectRaw("LOWER(TRIM(COALESCE(rw, ''))) AS rw_group_key, LOWER(TRIM(COALESCE(rt, ''))) AS rt_group_key, COUNT(*) AS aggregate")
            ->groupByRaw("LOWER(TRIM(COALESCE(rw, ''))), LOWER(TRIM(COALESCE(rt, '')))")
            ->get()->mapWithKeys(fn ($row) => [$this->beneficiaryGroupKey($row->rw_group_key, $row->rt_group_key) => (int) $row->aggregate]);

        if ($perPage === 'all') {
            $allPeople = $query->get();
            $people = new LengthAwarePaginator($allPeople, $allPeople->count(), max(1, $allPeople->count()), 1, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);
        } else {
            $people = $query->paginate((int) $perPage)->withQueryString();
        }
        $people->getCollection()->each(function (Counterparty $person) use ($groupTotals): void {
            $person->setAttribute('matching_group_total', $groupTotals->get($this->beneficiaryGroupKey($person->rw, $person->rt), 0));
        });
        $people->setPath(route('financial-v2.beneficiaries.index'))
            ->appends($request->only(['entity', 'q', 'status', 'beneficiary_type', 'rt', 'rw', 'coordinator', 'per_page']));

        return view('masjid.mrj.admin.financial-v2.distributions.beneficiaries', compact('entity', 'people', 'perPage'));
    }

    public function exportBeneficiaries(Request $request)
    {
        $entity = $this->context($request);
        $period = $request->validate([
            'start_month' => ['required', 'date_format:Y-m'],
            'end_month' => ['nullable', 'date_format:Y-m', 'after_or_equal:start_month'],
        ]);
        $start = CarbonImmutable::createFromFormat('Y-m-d', $period['start_month'].'-01')->startOfMonth();
        $endMonth = $period['end_month'] ?? $period['start_month'];
        $end = CarbonImmutable::createFromFormat('Y-m-d', $endMonth.'-01')->endOfMonth();
        $people = $this->people($request, $entity->id)->reorder()
            ->orderByRaw("CASE WHEN NULLIF(TRIM(rt), '') IS NULL OR NULLIF(TRIM(rw), '') IS NULL OR NULLIF(TRIM(rt_coordinator_name), '') IS NULL THEN 1 ELSE 0 END")
            ->orderByRaw("LOWER(TRIM(COALESCE(rt, ''))) ASC")
            ->orderByRaw("LOWER(TRIM(COALESCE(rw, ''))) ASC")
            ->orderByRaw("LOWER(TRIM(COALESCE(rt_coordinator_name, ''))) ASC")
            ->orderByRaw('LOWER(display_name) ASC')->orderBy('id')->get()->unique('id')->values();

        $months = [1 => 'JANUARI', 'FEBRUARI', 'MARET', 'APRIL', 'MEI', 'JUNI', 'JULI', 'AGUSTUS', 'SEPTEMBER', 'OKTOBER', 'NOVEMBER', 'DESEMBER'];
        $startLabel = $months[$start->month].' '.$start->year;
        $endLabel = $months[$end->month].' '.$end->year;
        $title = $start->isSameMonth($end)
            ? 'DAFTAR PENERIMA MANFAAT - '.$startLabel
            : 'DAFTAR PENERIMA MANFAAT - '.($start->year === $end->year
                ? $months[$start->month].' SAMPAI '.$endLabel
                : $startLabel.' SAMPAI '.$endLabel);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Penerima ZISWAF');
        $sheet->mergeCells('A1:D1')->setCellValueExplicit('A1', $title, DataType::TYPE_STRING);
        $sheet->mergeCells('A2:D2')->setCellValueExplicit('A2', 'Periode: '.$start->format('d/m/Y').' s.d. '.$end->format('d/m/Y'), DataType::TYPE_STRING);
        $sheet->fromArray(['No. Urut', 'No. Grup', 'Nama', 'Keterangan'], null, 'A4');

        $row = 5;
        $globalNumber = 0;
        $groups = $people->groupBy(function (Counterparty $person): string {
            $rt = trim((string) $person->rt);
            $rw = trim((string) $person->rw);
            $coordinator = trim((string) $person->rt_coordinator_name);

            return $rt === '' || $rw === '' || $coordinator === ''
                ? '__belum_ditentukan__'
                : mb_strtolower($rt.'|'.$rw.'|'.$coordinator, 'UTF-8');
        });
        foreach ($groups as $groupKey => $members) {
            $first = $members->first();
            $groupLabel = $groupKey === '__belum_ditentukan__'
                ? 'Belum Ditentukan'
                : 'RT '.trim((string) $first->rt).'/RW '.trim((string) $first->rw).' - '.trim((string) $first->rt_coordinator_name);
            $sheet->mergeCells("C{$row}:D{$row}")->setCellValueExplicit("C{$row}", $groupLabel, DataType::TYPE_STRING);
            $sheet->getStyle("A{$row}:D{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFD1FAE5');
            $sheet->getStyle("A{$row}:D{$row}")->getFont()->setBold(true)->getColor()->setARGB('FF064E3B');
            $row++;

            foreach ($members as $groupNumber => $person) {
                $globalNumber++;
                $sheet->setCellValue("A{$row}", $globalNumber);
                $sheet->setCellValue("B{$row}", $groupNumber + 1);
                // Explicit strings prevent a recipient name from becoming an Excel formula.
                $sheet->setCellValueExplicit("C{$row}", (string) $person->display_name, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("D{$row}", '', DataType::TYPE_STRING);
                $row++;
            }
        }

        $lastRow = max(4, $row - 1);
        $sheet->getStyle('A1:D1')->getFont()->setBold(true)->setSize(14)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A1:D1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF047857');
        $sheet->getStyle('A1:D2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle('A4:D4')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A4:D4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF065F46');
        $sheet->getStyle("A4:D{$lastRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FFCBD5E1');
        $sheet->getStyle("A4:D{$lastRow}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
        $sheet->getStyle("A5:B{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->freezePane('A5');
        foreach (['A' => 12, 'B' => 12, 'C' => 34, 'D' => 42] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 4)->setPrintArea("A1:D{$lastRow}");
        $sheet->getPageMargins()->setTop(0.5)->setRight(0.35)->setBottom(0.5)->setLeft(0.35);

        $filename = 'penerima-ziswaf-'.strtolower($entity->code).'-'.$start->format('Ym').'-'.$end->format('Ym').'.xlsx';

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function destroyBeneficiaries(Request $request)
    {
        $entity = $this->context($request);
        $input = $request->validate([
            'beneficiary_ids' => 'required|array|min:1',
            'beneficiary_ids.*' => 'required|uuid|distinct',
        ]);
        $result = $this->service->deleteBeneficiaries($entity->id, $input['beneficiary_ids'], $request->user()->id);
        $response = back();
        if ($result['deleted'] > 0) {
            $response->with('success', number_format($result['deleted'], 0, ',', '.').' penerima berhasil dihapus.');
        }
        if ($result['protected'] > 0) {
            $details = collect($result['blocked'])->map(function (array $blocked): string {
                $references = collect($blocked['references'])->map(fn (int $count, string $type): string => $type.' ('.$count.')')->implode(', ');

                return $blocked['name'].': '.$references;
            })->implode('; ');
            $response->with('warning', number_format($result['protected'], 0, ',', '.').' penerima tidak dapat dihapus karena sudah digunakan pada data terkait. Pertahankan data ini untuk menjaga riwayat dan audit keuangan. '.$details);
        }

        return $response;
    }

    public function beneficiary(Request $request, string $beneficiary)
    {
        $entity = $this->context($request);
        $person = Counterparty::forEntity($entity->id)->where('party_type', 'beneficiary')->findOrFail($beneficiary);
        $latestCorrections = DB::table('financial_v2_distribution_item_identity_corrections')
            ->select('distribution_item_id')->selectRaw('MAX(correction_no) as correction_no')->groupBy('distribution_item_id');
        $history = DistributionItem::query()
            ->leftJoinSub($latestCorrections, 'latest_identity_correction_no', fn ($join) => $join->on('latest_identity_correction_no.distribution_item_id', '=', 'financial_v2_distribution_items.id'))
            ->leftJoin('financial_v2_distribution_item_identity_corrections as latest_identity_correction', function ($join): void {
                $join->on('latest_identity_correction.distribution_item_id', '=', 'financial_v2_distribution_items.id')
                    ->on('latest_identity_correction.correction_no', '=', 'latest_identity_correction_no.correction_no');
            })
            ->whereRaw('COALESCE(latest_identity_correction.corrected_beneficiary_id, financial_v2_distribution_items.beneficiary_id) = ?', [$person->id])
            ->whereHas('distribution', fn ($q) => $q->forEntity($entity->id))
            ->select('financial_v2_distribution_items.*')
            ->with(['latestIdentityCorrection', 'distribution.program', 'distribution.realization.transaction'])
            ->latest('financial_v2_distribution_items.created_at')->paginate(20)->withQueryString();

        return view('masjid.mrj.admin.financial-v2.distributions.beneficiary', compact('entity', 'person', 'history'));
    }

    public function saveBeneficiary(Request $request, ?string $beneficiary = null)
    {
        $entity = $this->context($request);
        $person = $this->service->saveBeneficiary($entity->id, $request->all(), $beneficiary, $request->user()->id);

        return redirect()->route('financial-v2.beneficiaries.show', ['entity' => $entity->id, 'beneficiary' => $person->id])->with('success', 'Data penerima disimpan.');
    }

    public function beneficiaryNameDuplicates(Request $request)
    {
        $entity = $this->context($request);
        $input = $request->validate(['name' => 'required|string|max:240']);

        return response()->json($this->beneficiaryDuplicates->suggestions($entity->id, $input['name']));
    }

    public function beneficiaryImportTemplate(Request $request)
    {
        $entity = $this->context($request);
        abort_unless($entity->code === 'MRJ-ACTUAL', 404);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Template Penerima');
        $sheet->fromArray(BeneficiaryImportService::HEADERS, null, 'A1');
        $sheet->fromArray([
            ['[CONTOH] Siti Aminah', '081234567890', '03', '06', 'Pak Ahmad', 'Dhuafa', 'Aktif', 'Jl. Contoh No. 1', 'CONTOH lengkap — jangan dihapus penandanya.'],
            ['[CONTOH] Budi', '', '', '06', '', 'Belum ditentukan', 'Aktif', '', 'CONTOH sebagian kosong — jangan dihapus penandanya.'],
        ], null, 'A2');
        $sheet->getStyle('A1:I1')->getFont()->setBold(true);
        $sheet->getStyle('A2:I3')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFF2CC');
        foreach (range('A', 'I') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $sheet->getStyle('B2:B3')->getNumberFormat()->setFormatCode('@');

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'template-penerima-financial-v2.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function previewBeneficiaryImport(Request $request)
    {
        $entity = $this->context($request);
        abort_unless($entity->code === 'MRJ-ACTUAL', 404);
        $request->validate(['import_file' => ['required', 'file', 'mimes:xls,xlsx', 'max:10240']]);
        $file = $request->file('import_file');
        $extension = mb_strtolower($file->getClientOriginalExtension());
        $relativePath = $file->storeAs('financial-v2/beneficiary-imports', (string) Str::uuid().'.'.$extension, 'local');
        if (! is_string($relativePath)) {
            throw ValidationException::withMessages(['import_file' => 'File import tidak dapat disimpan sementara.']);
        }

        try {
            $preview = $this->beneficiaryImport->preview($entity->id, Storage::disk('local')->path($relativePath));
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($relativePath);
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            report($exception);
            throw ValidationException::withMessages(['import_file' => 'File Excel tidak dapat dibaca. Gunakan template resmi XLS/XLSX.']);
        }

        $token = Crypt::encryptString(json_encode([
            'entity_id' => $entity->id,
            'path' => $relativePath,
            'sha256' => hash_file('sha256', Storage::disk('local')->path($relativePath)),
            'expires_at' => now()->addMinutes(30)->timestamp,
        ], JSON_THROW_ON_ERROR));
        $view = $this->beneficiaries($request);

        return $view->with(['importPreview' => $preview, 'importToken' => $token]);
    }

    public function importBeneficiaries(Request $request)
    {
        $entity = $this->context($request);
        abort_unless($entity->code === 'MRJ-ACTUAL', 404);
        $input = $request->validate(['import_token' => ['required', 'string']]);
        try {
            $payload = json_decode(Crypt::decryptString($input['import_token']), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw ValidationException::withMessages(['import_file' => 'Token preview import tidak valid. Silakan preview ulang file.']);
        }
        $relativePath = (string) ($payload['path'] ?? '');
        $path = $relativePath !== '' ? Storage::disk('local')->path($relativePath) : '';
        $valid = ($payload['entity_id'] ?? null) === $entity->id
            && (int) ($payload['expires_at'] ?? 0) >= now()->timestamp
            && $relativePath !== ''
            && str_starts_with($relativePath, 'financial-v2/beneficiary-imports/')
            && Storage::disk('local')->exists($relativePath)
            && hash_equals((string) ($payload['sha256'] ?? ''), hash_file('sha256', $path));
        if (! $valid) {
            throw ValidationException::withMessages(['import_file' => 'Preview import sudah kedaluwarsa atau file berubah. Silakan preview ulang.']);
        }

        try {
            $result = $this->beneficiaryImport->import($entity->id, $path, $request->user()?->id);
        } finally {
            Storage::disk('local')->delete($relativePath);
        }

        return redirect()->route('financial-v2.beneficiaries.index', ['entity' => $entity->id])
            ->with('success', "{$result['created']} penerima baru diimpor; {$result['skipped']} baris duplikat/tidak valid dilewati.");
    }

    public function index(Request $request)
    {
        if (! $request->filled('entity')) {
            return $this->chooseEntity();
        }
        $entity = $this->context($request);
        $request->validate(['archive' => 'nullable|in:active,archived,all', 'program_id' => 'nullable|uuid', 'next_start' => 'nullable|date_format:Y-m-d', 'next_end' => 'nullable|date_format:Y-m-d']);
        if (in_array($request->input('archive'), ['archived', 'all'], true)) abort_unless(Distribution::canManageArchive($request->user()), 403);
        $programs = Program::forEntity($entity->id)->orderBy('name')->get();
        $filterPrograms = Program::forEntity($entity->id)->whereHas('distributions', function ($query) use ($request): void {
            if ($request->input('archive') === 'archived') $query->onlyTrashed();
            if ($request->input('archive') === 'all') $query->withTrashed();
        })->orderBy('name')->get();
        $distributions = Distribution::forEntity($entity->id)->when($request->input('program_id'), fn ($q, $id) => $q->where('program_id', $id))
            ->when($request->input('archive') === 'archived', fn ($q) => $q->onlyTrashed())
            ->when($request->input('archive') === 'all', fn ($q) => $q->withTrashed())
            ->with(['program', 'realization.transaction'])->withCount(['items' => fn ($q) => $q->withoutGlobalScope('active_distribution')])->withSum(['items' => fn ($q) => $q->withoutGlobalScope('active_distribution')], 'amount')->orderByDesc('starts_on')->paginate(20)->withQueryString();

        return view('masjid.mrj.admin.financial-v2.distributions.index', compact('entity', 'programs', 'filterPrograms', 'distributions'));
    }

    public function store(Request $request)
    {
        $entity = $this->context($request);
        $distribution = $request->boolean('copy_previous')
            ? $this->service->copyPrevious($entity->id, $request->all(), $request->user()->id)
            : $this->service->create($entity->id, $request->all(), $request->user()->id);

        return redirect()->route('financial-v2.distributions.show', ['entity' => $entity->id, 'distribution' => $distribution->id])->with('success', 'Draft penyaluran dibuat.');
    }

    public function show(Request $request, string $distribution)
    {
        $entity = $this->context($request);
        $distribution = Distribution::forEntity($entity->id)->with([
            'program', 'items.distribution', 'items.beneficiary', 'items.latestIdentityCorrection.correctedBeneficiary', 'items.identityCorrections.correctedBeneficiary', 'items.identityCorrections.correctedBy', 'copiedFrom.items.latestIdentityCorrection',
            'realization.transaction.splits.fund',
            'realization.budgetAllocationVersion.allocation.program',
            'realization.budgetAllocationVersion.fundings.fund',
        ])->findOrFail($distribution);
        $total = DecimalAmount::sum($distribution->items->pluck('amount'));
        $peopleQuery = $this->people($request, $entity->id);
        if (! $request->has('status')) {
            $peopleQuery->where('status', 'active');
        }
        $people = $peopleQuery->get();
        $replacementCandidates = ($distribution->status === 'draft' && $distribution->realization_id === null) || ($request->user()?->hasRole('SuperAdmin') ?? false)
            ? Counterparty::forEntity($entity->id)
                ->where('party_type', 'beneficiary')
                ->where('status', 'active')
                ->orderBy('display_name')
                ->orderBy('id')
                ->get()
            : collect();
        $realizations = $distribution->realization_id ? collect() : $this->realizationLinks->candidates($distribution);
        $oldIds = $distribution->copiedFrom?->items->map->effective_recipient_key ?? collect();
        $newIds = $distribution->items->map->effective_recipient_key;
        $continuity = ['previous' => $oldIds->count(), 'current' => $newIds->count(), 'added' => $newIds->diff($oldIds)->count(), 'removed' => $oldIds->diff($newIds)->count()];

        return view('masjid.mrj.admin.financial-v2.distributions.show', compact('entity', 'distribution', 'total', 'people', 'replacementCandidates', 'realizations', 'continuity'));
    }

    public function export(Request $request, string $distribution)
    {
        $entity = $this->context($request);
        $distribution = Distribution::forEntity($entity->id)
            ->with(['program', 'items.beneficiary', 'items.latestIdentityCorrection.correctedBeneficiary'])
            ->findOrFail($distribution);

        $items = $distribution->items->unique('id')->sort(function (DistributionItem $left, DistributionItem $right): int {
            $leftIdentity = $left->effective_identity_snapshot;
            $rightIdentity = $right->effective_identity_snapshot;
            foreach (['rw', 'rt', 'display_name'] as $field) {
                $comparison = strnatcasecmp(trim((string) ($leftIdentity[$field] ?? '')), trim((string) ($rightIdentity[$field] ?? '')));
                if ($comparison !== 0) return $comparison;
            }

            return strcmp((string) $left->id, (string) $right->id);
        })->values();

        $allRegionsMissing = $items->isNotEmpty() && $items->every(function (DistributionItem $item): bool {
            $identity = $item->effective_identity_snapshot;

            return trim((string) ($identity['rt'] ?? '')) === '' && trim((string) ($identity['rw'] ?? '')) === '';
        });
        $groups = $allRegionsMissing
            ? collect([['label' => null, 'items' => $items]])
            : $items->groupBy(function (DistributionItem $item): string {
                $identity = $item->effective_identity_snapshot;
                $rt = trim((string) ($identity['rt'] ?? ''));
                $rw = trim((string) ($identity['rw'] ?? ''));

                return $rt === '' || $rw === '' ? '__missing__' : mb_strtolower($rw.'|'.$rt, 'UTF-8');
            })->map(function ($members, string $key): array {
                $identity = $members->first()->effective_identity_snapshot;

                return [
                    'label' => $key === '__missing__' ? 'RT/RW Belum Diisi' : 'RT '.trim((string) $identity['rt']).' / RW '.trim((string) $identity['rw']),
                    'items' => $members->sort(function (DistributionItem $left, DistributionItem $right): int {
                        $comparison = strnatcasecmp(
                            trim((string) ($left->effective_identity_snapshot['display_name'] ?? '')),
                            trim((string) ($right->effective_identity_snapshot['display_name'] ?? ''))
                        );

                        return $comparison !== 0 ? $comparison : strcmp((string) $left->id, (string) $right->id);
                    })->values(),
                ];
            })->values();

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Penerima Penyaluran');
        $sheet->mergeCells('A1:K1')->setCellValueExplicit('A1', 'DAFTAR PENERIMA PENYALURAN SANTUNAN', DataType::TYPE_STRING);
        $sheet->mergeCells('A2:K2')->setCellValueExplicit('A2', 'Program: '.$distribution->program->name.' | Penyaluran: '.$distribution->title, DataType::TYPE_STRING);
        $sheet->mergeCells('A3:K3')->setCellValueExplicit('A3', 'Periode: '.$distribution->period_label.' ('.$distribution->starts_on->format('d/m/Y').' - '.$distribution->ends_on->format('d/m/Y').')', DataType::TYPE_STRING);
        $sheet->mergeCells('A4:K4')->setCellValueExplicit('A4', 'Entity: '.$entity->name.' | Diekspor: '.now()->format('d/m/Y H:i').' WIB', DataType::TYPE_STRING);

        $headers = ['No.', 'Nama Penerima', 'Kategori', 'Alamat', 'RT', 'RW', 'PIC/Koordinator', 'Kontak', 'Nominal', 'Status Penyaluran', 'Keterangan'];
        $row = 6;
        $number = 0;
        $headerRows = [];
        foreach ($groups as $group) {
            if ($group['label'] !== null) {
                $sheet->mergeCells("A{$row}:K{$row}")->setCellValueExplicit("A{$row}", $group['label'], DataType::TYPE_STRING);
                $sheet->getStyle("A{$row}:K{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFD1FAE5');
                $sheet->getStyle("A{$row}:K{$row}")->getFont()->setBold(true)->getColor()->setARGB('FF064E3B');
                $row++;
            }
            $sheet->fromArray($headers, null, "A{$row}");
            $headerRows[] = $row;
            $sheet->getStyle("A{$row}:K{$row}")->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
            $sheet->getStyle("A{$row}:K{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF047857');
            $row++;

            foreach ($group['items'] as $item) {
                $number++;
                $identity = $item->effective_identity_snapshot;
                $values = [
                    $number,
                    (string) ($identity['display_name'] ?? ''),
                    $item->beneficiary_type_resolution['label'],
                    (string) ($identity['address'] ?? ''),
                    (string) ($identity['rt'] ?? ''),
                    (string) ($identity['rw'] ?? ''),
                    (string) ($identity['rt_coordinator_name'] ?? ''),
                    (string) ($identity['contact_reference'] ?? ''),
                    (float) $item->amount,
                    strtoupper((string) $distribution->status),
                    (string) ($item->notes ?? ''),
                ];
                foreach ($values as $columnIndex => $value) {
                    $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1).$row;
                    if (is_string($value)) $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
                    else $sheet->setCellValue($cell, $value);
                }
                $row++;
            }
        }

        if ($groups->isEmpty()) {
            $sheet->fromArray($headers, null, 'A6');
            $headerRows[] = 6;
            $sheet->getStyle('A6:K6')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
            $sheet->getStyle('A6:K6')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF047857');
            $sheet->mergeCells('A7:K7')->setCellValueExplicit('A7', 'Belum ada penerima pada penyaluran ini.', DataType::TYPE_STRING);
            $row = 8;
        }

        $lastRow = max(6, $row - 1);
        $firstHeaderRow = $headerRows[0];
        $sheet->getStyle('A1:K1')->getFont()->setBold(true)->setSize(14)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A1:K1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF065F46');
        $sheet->getStyle('A1:K4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle("A6:K{$lastRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FFCBD5E1');
        $sheet->getStyle("A6:K{$lastRow}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
        $sheet->getStyle("I6:I{$lastRow}")->getNumberFormat()->setFormatCode('[$Rp-421] #,##0.00');
        foreach (['A' => 7, 'B' => 28, 'C' => 18, 'D' => 36, 'E' => 8, 'F' => 8, 'G' => 24, 'H' => 18, 'I' => 18, 'J' => 18, 'K' => 30] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->freezePane('A'.($firstHeaderRow + 1));
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($firstHeaderRow, $firstHeaderRow)->setPrintArea("A1:K{$lastRow}");
        $sheet->getPageMargins()->setTop(0.5)->setRight(0.3)->setBottom(0.5)->setLeft(0.3);

        $filename = 'Daftar-Penerima-Penyaluran-'.Str::slug($distribution->title).'-'.now()->format('Ymd').'.xlsx';

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function exportReference(Request $request, string $distribution)
    {
        $entity = $this->context($request);
        $distribution = Distribution::forEntity($entity->id)
            ->with(['items.beneficiary', 'items.latestIdentityCorrection.correctedBeneficiary'])
            ->findOrFail($distribution);

        $items = $distribution->items->unique('id')->sort(function (DistributionItem $left, DistributionItem $right): int {
            $leftIdentity = $left->effective_identity_snapshot;
            $rightIdentity = $right->effective_identity_snapshot;
            foreach (['rw', 'rt', 'display_name'] as $field) {
                $comparison = strnatcasecmp(trim((string) ($leftIdentity[$field] ?? '')), trim((string) ($rightIdentity[$field] ?? '')));
                if ($comparison !== 0) return $comparison;
            }

            return strcmp((string) $left->id, (string) $right->id);
        })->values();

        $groups = $items->groupBy(function (DistributionItem $item): string {
                $identity = $item->effective_identity_snapshot;
                $rt = trim((string) ($identity['rt'] ?? ''));
                $rw = trim((string) ($identity['rw'] ?? ''));

                return $rt === '' && $rw === '' ? '__missing__' : mb_strtolower($rw.'|'.$rt, 'UTF-8');
            })->map(function ($members, string $key): array {
                $identity = $members->first()->effective_identity_snapshot;
                $pic = $members->map(fn (DistributionItem $item): string => trim((string) ($item->effective_identity_snapshot['rt_coordinator_name'] ?? '')))
                    ->filter()->unique(fn (string $value): string => mb_strtolower($value, 'UTF-8'))->implode(', ');
                $region = $key === '__missing__'
                    ? 'RT/RW Belum Diisi'
                    : 'RT '.(trim((string) ($identity['rt'] ?? '')) ?: '—').' / RW '.(trim((string) ($identity['rw'] ?? '')) ?: '—');
                $sortedMembers = $members->unique('id')->sort(function (DistributionItem $left, DistributionItem $right): int {
                    $comparison = strnatcasecmp(
                        trim((string) ($left->effective_identity_snapshot['display_name'] ?? '')),
                        trim((string) ($right->effective_identity_snapshot['display_name'] ?? ''))
                    );

                    return $comparison !== 0 ? $comparison : strcmp((string) $left->id, (string) $right->id);
                })->values();

                return [
                    'label' => $pic === '' ? $region : $region.' - '.$pic,
                    'items' => $sortedMembers,
                    'recipient_count' => $sortedMembers->count(),
                ];
            })->values();

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Acuan Penyaluran');
        $sheet->mergeCells('A1:F1')->setCellValueExplicit('A1', 'DAFTAR PENERIMA PENYALURAN SANTUNAN', DataType::TYPE_STRING);
        $sheet->mergeCells('A2:F2')->setCellValueExplicit('A2', 'Periode:', DataType::TYPE_STRING);
        $sheet->mergeCells('A3:F3')->setCellValueExplicit('A3', 'Masjid Raudhotul Jannah TCE', DataType::TYPE_STRING);
        $sheet->fromArray(['No. Total', 'No.', 'Nama', 'PIC', 'TTD', 'Catatan'], null, 'A5');

        $row = 6;
        $totalNumber = 0;
        $groupHeadingRows = [];
        $pastelColors = [
            'FFFFE4E6', 'FFDBEAFE', 'FFDCFCE7', 'FFFEF3C7',
            'FFF3E8FF', 'FFCFFAFE', 'FFFFEDD5', 'FFE0E7FF',
            'FFFCE7F3', 'FFECFCCB', 'FFCCFBF1', 'FFF1F5F9',
            'FFFDE68A', 'FFDDEAFE', 'FFE9D5FF', 'FFFECACA',
        ];
        foreach ($groups as $groupIndex => $group) {
            $heading = $group['label'].' | Total Penerima: '.$group['recipient_count'].' Orang | Total Penerima (Aktual): ______ Orang';
            $sheet->mergeCells("A{$row}:F{$row}")->setCellValueExplicit("A{$row}", $heading, DataType::TYPE_STRING);
            $groupHeadingRows[$row] = $pastelColors[$groupIndex % count($pastelColors)];
            $row++;

            foreach ($group['items'] as $itemIndex => $item) {
                $totalNumber++;
                $identity = $item->effective_identity_snapshot;
                $values = [
                    $totalNumber,
                    $itemIndex + 1,
                    (string) ($identity['display_name'] ?? ''),
                    (string) ($identity['rt_coordinator_name'] ?? ''),
                    '',
                    (string) ($item->notes ?? ''),
                ];
                foreach ($values as $columnIndex => $value) {
                    $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1).$row;
                    if (is_string($value)) $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
                    else $sheet->setCellValue($cell, $value);
                }
                $row++;
            }
        }

        if ($groups->isEmpty()) {
            $sheet->mergeCells('A6:F6')->setCellValueExplicit('A6', 'Belum ada penerima pada penyaluran ini.', DataType::TYPE_STRING);
            $row = 7;
        }

        $lastRow = max(5, $row - 1);
        $sheet->getDefaultRowDimension()->setRowHeight(16);
        $sheet->getStyle("A1:F{$lastRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A1:F1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A1:F3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle('A5:F5')->getFont()->setBold(true);
        $sheet->getStyle('A5:F5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle("A5:F{$lastRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FF4B5563');
        $sheet->getStyle("A5:F{$lastRow}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle("A6:B{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("E6:E{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("F6:F{$lastRow}")->getAlignment()->setWrapText(true);
        foreach ($groupHeadingRows as $headingRow => $color) {
            $sheet->getStyle("A{$headingRow}:F{$headingRow}")->getFont()->setBold(true);
            $sheet->getStyle("A{$headingRow}:F{$headingRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($color);
            $sheet->getStyle("A{$headingRow}:F{$headingRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT)->setWrapText(false)->setShrinkToFit(true);
            $sheet->getStyle("A{$headingRow}:F{$headingRow}")->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FF4B5563');
        }
        foreach (['A' => 10, 'B' => 6, 'C' => 24, 'D' => 18, 'E' => 18, 'F' => 25] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->freezePane('A6');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(5, 5)->setPrintArea("A1:F{$lastRow}")->setHorizontalCentered(true);
        $sheet->getPageMargins()->setTop(0.3)->setRight(0.3)->setBottom(0.3)->setLeft(0.3)->setHeader(0.2)->setFooter(0.2);
        $sheet->getHeaderFooter()->setOddFooter('&CHalaman &P dari &N');

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'MRJ_ZISWAF_Daftar_Penerima_Bantuan_Bulanan_Zakat_Maal_Dhuafa.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function updatePeriod(Request $request, string $distribution)
    {
        abort_unless(Distribution::canEditPeriod($request->user()), 403);
        $entity = $this->context($request);
        $filters = $request->validate(['archive' => 'nullable|in:active,all', 'program_id' => 'nullable|uuid', 'page' => 'nullable|integer|min:1']);
        $warning = $this->service->updatePeriod($entity->id, $distribution, $request->all(), $request->user()->id);

        $response = redirect()->route('financial-v2.distributions.index', ['entity' => $entity->id] + $filters)
            ->with('success', 'Periode bisnis penyaluran berhasil diperbarui.');
        if ($warning !== null) {
            $response->with('distribution_period_warning', $warning);
        }

        return $response;
    }

    public function destroy(Request $request, string $distribution)
    {
        abort_unless(Distribution::canManageArchive($request->user()), 403);
        $entity = $this->context($request);
        $filters = $request->validate(['archive' => 'nullable|in:active,archived,all', 'program_id' => 'nullable|uuid', 'page' => 'nullable|integer|min:1']);
        $this->service->deleteDistribution($entity->id, $distribution, $request->user()->id);

        return redirect()->route('financial-v2.distributions.index', ['entity' => $entity->id] + $filters)
            ->with('success', 'Penyaluran berhasil dihapus dari daftar. Riwayat dan data keuangan tetap tersimpan.');
    }

    public function restore(Request $request, string $distribution)
    {
        abort_unless(Distribution::canManageArchive($request->user()), 403);
        $entity = $this->context($request);
        $filters = $request->validate(['archive' => 'nullable|in:active,archived,all', 'program_id' => 'nullable|uuid', 'page' => 'nullable|integer|min:1']);
        $this->service->restoreDistribution($entity->id, $distribution, $request->user()->id);
        return redirect()->route('financial-v2.distributions.index', ['entity' => $entity->id] + $filters)->with('success', 'Penyaluran berhasil dipulihkan ke daftar aktif.');
    }

    public function item(Request $request, string $distribution, ?string $item = null)
    {
        $entity = $this->context($request);
        if ($item === null && ! $request->isMethod('delete') && $request->has('items')) {
            $count = count($request->input('items', []));
            $this->service->addItemsToDraft($entity->id, $distribution, $request->all(), $request->user()->id);

            return back()->with('success', $count.' penerima ditambahkan ke draft.')
                ->with('distribution_batch_added', true);
        }
        $this->service->item($entity->id, $distribution, $request->all(), $item, $request->isMethod('delete'), $request->user()->id);

        return back()->with('success', $request->boolean('replace_beneficiary')
            ? 'Penerima berhasil diganti. Nominal bantuan dan data keuangan tidak berubah.'
            : 'Daftar penerima diperbarui.');
    }

    public function correctRecipientIdentity(Request $request, string $distribution, string $item)
    {
        abort_unless($request->user()?->hasRole('SuperAdmin'), 403);
        $entity = $this->context($request);
        $this->identityCorrections->correct($entity->id, $distribution, $item, $request->all(), $request->user()->id);

        return redirect()->route('financial-v2.distributions.show', ['entity' => $entity->id, 'distribution' => $distribution])
            ->with('success', 'Koreksi identitas penerima tersimpan. Fakta pembayaran dan data keuangan tidak berubah.');
    }

    public function finalize(Request $request, string $distribution)
    {
        $entity = $this->context($request);
        $input = $request->validate(['realization_id' => 'required|uuid', 'revision' => 'required|integer|min:0']);
        $this->realizationLinks->link($entity->id, $distribution, $input['realization_id'], (int) $input['revision'], $request->user()->id);

        return redirect()->route('financial-v2.distributions.show', ['distribution' => $distribution, 'entity' => $entity->id])
            ->with('success', 'Penyaluran berhasil ditautkan ke Realisasi yang sudah ada.');
    }

    private function chooseEntity()
    {
        return view('masjid.mrj.admin.financial-v2.distributions.entity', ['entity' => null, 'entities' => AccountingEntity::where('status', 'active')->orderBy('name')->get()]);
    }

    private function beneficiaryGroupKey(?string $rw, ?string $rt): string
    {
        return mb_strtolower(trim((string) $rw))."\x1F".mb_strtolower(trim((string) $rt));
    }
}
