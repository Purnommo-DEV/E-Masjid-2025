<?php

namespace App\Http\Controllers\FinancialV2;

use App\Domain\FinancialV2\DecimalAmount;
use App\Domain\FinancialV2\Reporting\FinancialReportService;
use App\Domain\FinancialV2\Reporting\FridayZiswafReportService;
use App\Domain\FinancialV2\Reporting\DistributionReportingService;
use App\Domain\FinancialV2\Reporting\PostedLedgerQuery;
use App\Domain\FinancialV2\Reporting\InternalZiswafScope;
use App\Domain\FinancialV2\Reporting\PublicZiswafReportService;
use App\Domain\FinancialV2\Reporting\ZiswafFundScope;
use App\Domain\FinancialV2\Reporting\ZiswafReportingV2Service;
use App\Domain\FinancialV2\Reporting\ZiswafRunningBalanceService;
use App\Http\Middleware\InternalZiswafDashboardAccess;
use App\Models\FinancialV2\AccountingEntity;
use App\Models\FinancialV2\Attachment;
use App\Models\FinancialV2\AttachmentLink;
use App\Models\FinancialV2\Distribution;
use App\Models\FinancialV2\FinancialTransaction;
use App\Models\FinancialV2\FundRealization;
use App\Models\FinancialV2\TransactionType;
use App\Support\ZiswafPdfQrCode;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class InternalZiswafDashboardController
{
    public function __construct(
        private readonly ZiswafReportingV2Service $reports,
        private readonly PostedLedgerQuery $ledger,
        private readonly FinancialReportService $financialReports,
        private readonly ZiswafFundScope $fundScope,
        private readonly PublicZiswafReportService $publicReports,
        private readonly ZiswafRunningBalanceService $runningBalances,
        private readonly DistributionReportingService $distributionReports,
        private readonly FridayZiswafReportService $fridayReports,
    ) {}

    public function preview(Request $request)
    {
        return $this->landingResponse(returningToDistribution: InternalZiswafDashboardAccess::intendedDistribution($request) !== null);
    }

    public function access(Request $request, string $token)
    {
        $this->assertValidAccessToken($token);

        return $this->landingResponse($token, InternalZiswafDashboardAccess::intendedDistribution($request) !== null);
    }

    public function exchange(Request $request)
    {
        $token = (string) $request->input('token');
        abort_unless(preg_match('/^[A-HJ-NP-Za-km-z2-9]{5,10}$/', $token), 404);
        $this->assertValidAccessToken($token);
        $hash = strtolower(trim((string) config('financial_reporting.internal_ziswaf_dashboard.token_hash')));
        $request->session()->regenerate();
        $request->session()->put(InternalZiswafDashboardAccess::SESSION_KEY, [
            'fingerprint' => hash('sha256', $hash),
            'expires_at' => now()->addMinutes(max(5, (int) config('financial_reporting.internal_ziswaf_dashboard.session_minutes', 120)))->timestamp,
        ]);

        $distribution = InternalZiswafDashboardAccess::intendedDistribution($request, consume: true);

        return $distribution !== null
            ? redirect()->route('internal.ziswaf.distributions.show', ['distribution' => $distribution])
            : redirect()->route('internal.ziswaf.dashboard');
    }

    private function assertValidAccessToken(string $token): void
    {
        $hash = strtolower(trim((string) config('financial_reporting.internal_ziswaf_dashboard.token_hash')));
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $hash) && hash_equals($hash, hash('sha256', $token)), 404);
    }

    private function landingResponse(?string $token = null, bool $returningToDistribution = false)
    {
        $response = response()->view('masjid.mrj.guest.financial-v2.internal-ziswaf-access', [
            'accessToken' => $token,
            'returningToDistribution' => $returningToDistribution,
        ]);
        $response->headers->set('Cache-Control', $token === null && ! $returningToDistribution ? 'public, max-age=3600' : 'private, no-store, max-age=0');
        if ($token !== null || $returningToDistribution) {
            $response->headers->set('Pragma', 'no-cache');
        }
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'self'; img-src 'self'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        return $response;
    }

    public function index(Request $request)
    {
        $input = $this->validated($request);
        $this->fridayReports->period($input['friday_date'] ?? null, $input['friday_previous_date'] ?? null, $input['friday_current_date'] ?? null);
        $summary = $this->summaryContext($input, true);
        $entity = $summary['entity'];
        $latest = $summary['latest'];
        $from = $summary['from'];
        $through = $summary['through'];
        $report = $summary['report'];
        $positionReport = $summary['positionReport'];
        $runningBalance = $summary['runningBalance'];
        $operationalDistributions = $this->distributionReports->operationalScope(
            $entity->id,
            $this->fundScope->ids($entity),
            true,
        );
        $balanceRows = collect($runningBalance['rows']);
        $transactions = collect($report['transactions']);
        $transactionIds = $transactions->pluck('transaction_id')
            ->merge($balanceRows->pluck('transaction_id'))
            ->filter()
            ->unique()
            ->values();
        $transactionDates = FinancialTransaction::query()
            ->where('accounting_entity_id', $entity->id)
            ->whereIn('id', $transactionIds)
            ->with('latestDateCorrection')
            ->get(['id', 'business_date', 'accounting_date'])
            ->keyBy('id');
        $balanceRows = $balanceRows->map(function (array $row) use ($transactionDates): array {
            $transaction = $transactionDates->get($row['transaction_id']);

            return $row + [
                'effective_business_date' => $transaction?->effective_business_date?->toDateString(),
                'accounting_date' => $transaction?->accounting_date?->toDateString() ?? $row['date'],
                'business_date_corrected' => $transaction?->latestDateCorrection !== null,
            ];
        });
        $attachmentCounts = AttachmentLink::query()->where('accounting_entity_id', $entity->id)
            ->where('target_type', 'transaction')->where('status', 'active')
            ->whereIn('target_id', $transactions->pluck('transaction_id'))->select('target_id')
            ->selectRaw('COUNT(*) as aggregate')->groupBy('target_id')->pluck('aggregate', 'target_id');
        $transactions = $transactions->map(function (array $row) use ($attachmentCounts, $transactionDates): array {
            $transaction = $transactionDates->get($row['transaction_id']);
            $accountingDate = $transaction?->accounting_date?->toDateString() ?? $row['date'];
            $effectiveBusinessDate = $transaction?->effective_business_date?->toDateString();

            return $row + [
                'effective_business_date' => $effectiveBusinessDate,
                'accounting_date' => $accountingDate,
                'display_date' => ($row['accounting_date_corrected'] ?? false) ? $accountingDate : $effectiveBusinessDate,
                'business_date_corrected' => $transaction?->latestDateCorrection !== null,
                'attachment_count' => ($row['complete_access'] ?? false) ? (int) $attachmentCounts->get($row['transaction_id'], 0) : 0,
            ];
        })->sort(function (array $left, array $right): int {
            $dateOrder = strcmp((string) $right['accounting_date'], (string) $left['accounting_date']);
            if ($dateOrder !== 0) {
                return $dateOrder;
            }

            $sequenceOrder = ((int) ($right['posting_sequence'] ?? 0)) <=> ((int) ($left['posting_sequence'] ?? 0));

            return $sequenceOrder !== 0
                ? $sequenceOrder
                : strcmp((string) $right['transaction_id'], (string) $left['transaction_id']);
        })->values();
        return view('masjid.mrj.guest.financial-v2.internal-ziswaf-dashboard', [
            'entity' => $entity, 'filters' => $input + ['from' => $from, 'through' => $through], 'report' => $report,
            'periodFrom' => $from, 'periodThrough' => $through,
            'runningBalanceFrom' => $summary['runningBalanceFrom'],
            'positionReport' => $positionReport, 'latestDate' => $latest,
            'runningBalance' => $runningBalance, 'runningBalanceRows' => $balanceRows,
            'allocation' => $summary['allocation'], 'realization' => $summary['realization'],
            'remainingAllocation' => $summary['remainingAllocation'],
            'transactions' => $transactions,
            'operationalDistributions' => $operationalDistributions,
            'options' => $this->options($entity),
            'fridayReport' => $this->fridayReports->report($entity, $input['friday_date'] ?? null, $input['friday_previous_date'] ?? null, $input['friday_current_date'] ?? null),
        ]);
    }

    public function summaryPdf(Request $request)
    {
        $input = $this->validated($request);
        $summary = $this->summaryContext($input);
        $generatedAt = now();
        $logoPath = public_path('pwa/mrj-logo.png');
        $logoDataUri = is_file($logoPath)
            ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoPath))
            : null;
        $qr = new ZiswafPdfQrCode;
        $distributionQrCodes = [];
        foreach ($summary['report']['distributions']['events'] as $event) {
            if (($code = $qr->distribution($event, $summary['entity']->id)) !== null) {
                $distributionQrCodes[$event['distribution_id']] = $code;
            }
        }

        $pdf = Pdf::loadView('masjid.mrj.guest.financial-v2.internal-ziswaf-summary-pdf', [
            ...$summary,
            'filters' => $input + ['from' => $summary['from'], 'through' => $summary['through']],
            'generatedAt' => $generatedAt,
            'logoDataUri' => $logoDataUri,
            'reportQr' => $qr->report(),
            'distributionQrCodes' => $distributionQrCodes,
        ])->setPaper('a4', 'portrait');
        $pdf->render();

        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $printedAt = $generatedAt->format('d/m/Y H:i').' WIB';
        $period = CarbonImmutable::parse($summary['from'])->format('d/m/Y').' - '.CarbonImmutable::parse($summary['through'])->format('d/m/Y');
        $canvas->page_script(static function (int $pageNumber, int $pageCount, $pageCanvas) use ($font, $printedAt, $period): void {
            $pageCanvas->line(36, 790, 559, 790, [0.82, 0.88, 0.85], 0.5);
            $pageCanvas->text(36, 801, 'Masjid Raudhotul Jannah - Dicetak '.$printedAt, $font, 6.5, [0.35, 0.42, 0.39]);
            $pageCanvas->text(350, 801, sprintf('%s - Hal. %d/%d', $period, $pageNumber, $pageCount), $font, 6.5, [0.35, 0.42, 0.39]);
        });

        $response = $pdf->download('ringkasan-ziswaf-'.$summary['from'].'-sampai-'.$summary['through'].'.pdf');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    public function transaction(Request $request, FinancialTransaction $transaction)
    {
        $entity = $this->entity();
        abort_unless($transaction->accounting_entity_id === $entity->id, 404);
        $grantFundIds = $this->fundScope->ids($entity);
        $permission = (new InternalZiswafScope($this->ledger))->permissions($entity->id, $grantFundIds, [$transaction->id])[$transaction->id] ?? [];
        abort_unless($permission['accessible'] ?? false, 404);
        $transaction->load(['type', 'splits.fund', 'primaryFinancialAccount', 'counterparty', 'category', 'latestDateCorrection', 'realization.budgetAllocationVersion.allocation.program']);
        $input = $this->validated($request);
        $fundIds = isset($input['fund_id']) ? array_values(array_intersect($grantFundIds, [$input['fund_id']])) : $grantFundIds;
        $dates = $this->ledger->journals($entity->id, '9999-12-31')->where('financial_transaction.id', $transaction->id)
            ->get(['journal.accounting_date']);
        $history = $this->reports->report($entity, $dates->min('accounting_date'), $dates->max('accounting_date'), $fundIds, [
            'internal_ziswaf_scope' => true,
            ...array_intersect_key($input, array_flip(['fund_id', 'type', 'program_id', 'category_id'])),
        ]);
        $row = collect($history['transactions'])->firstWhere('transaction_id', $transaction->id);
        abort_unless($row !== null, 404);
        $transactionSummary = [
            'id' => $transaction->id,
            'description' => $row['description'], 'fund' => $row['fund'], 'type' => $row['type'],
            'status' => $transaction->status,
            'amount' => $row['delta'],
            'gross_amount' => $permission['complete'] ? $transaction->gross_amount : null,
            'business_date' => $transaction->effective_business_date?->format('d/m/Y') ?? '—',
            'accounting_date' => $transaction->accounting_date?->format('d/m/Y') ?? '—',
            'business_date_corrected' => $transaction->latestDateCorrection !== null,
            'category' => $permission['complete'] ? ($transaction->category?->name ?? '—') : '—',
            'counterparty' => $permission['complete'] ? ($transaction->counterparty?->display_name ?? '—') : '—',
        ];
        $attachments = AttachmentLink::query()->where('financial_v2_attachment_links.accounting_entity_id', $entity->id)
            ->where('target_type', 'transaction')->where('target_id', $transaction->id)->where('financial_v2_attachment_links.status', 'active')
            ->join('financial_v2_attachments as attachment', 'attachment.id', '=', 'financial_v2_attachment_links.attachment_id')
            ->where('attachment.status', 'active')->orderByDesc('financial_v2_attachment_links.created_at')
            ->get(['attachment.id', 'attachment.original_filename', 'attachment.media_type', 'attachment.byte_size', 'attachment.received_at', 'financial_v2_attachment_links.evidence_type']);
        if (! $permission['complete']) {
            $attachments = collect();
        }

        return view('masjid.mrj.guest.financial-v2.internal-ziswaf-transaction', compact('entity', 'transactionSummary', 'attachments'));
    }

    public function distribution(Request $request, Distribution $distribution)
    {
        $entity = $this->entity();
        abort_unless($distribution->accounting_entity_id === $entity->id, 404);
        $report = $this->reports->report($entity, $distribution->starts_on->toDateString(), $distribution->ends_on->toDateString(), $this->fundScope->ids($entity), ['internal_ziswaf_scope' => true]);
        $reported = collect($report['distributions']['events'])->firstWhere('distribution_id', $distribution->id);
        abort_unless($reported !== null, 404);
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'rt' => ['nullable', 'string', 'max:10'],
            'rw' => ['nullable', 'string', 'max:10'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $distribution->load([
            'program', 'realization.transaction.type', 'realization.transaction.splits.fund', 'realization.transaction.latestDateCorrection',
            'realization.budgetAllocationVersion.allocation.program',
        ]);
        $distribution->setRelation('realization', FundRealization::query()->with([
            'transaction.type', 'transaction.splits.fund', 'transaction.latestDateCorrection',
            'budgetAllocationVersion.allocation.program',
        ])->findOrFail($reported['effective_realization_id']));
        $latestCorrectionNumbers = DB::table('financial_v2_distribution_item_identity_corrections')
            ->select('distribution_item_id')->selectRaw('MAX(correction_no) as correction_no')->groupBy('distribution_item_id');
        $effectiveSnapshot = 'COALESCE(identity_correction.corrected_identity_snapshot, financial_v2_distribution_items.identity_snapshot)';
        $snapshotValue = function (string $field) use ($effectiveSnapshot): string {
            $value = "JSON_EXTRACT({$effectiveSnapshot}, '$.{$field}')";

            return "CASE WHEN JSON_TYPE({$value}) = 'NULL' THEN NULL ELSE JSON_UNQUOTE({$value}) END";
        };
        $itemsQuery = $distribution->items()
            ->leftJoinSub($latestCorrectionNumbers, 'latest_identity_correction_no', fn ($join) => $join->on('latest_identity_correction_no.distribution_item_id', '=', 'financial_v2_distribution_items.id'))
            ->leftJoin('financial_v2_distribution_item_identity_corrections as identity_correction', function ($join): void {
                $join->on('identity_correction.distribution_item_id', '=', 'financial_v2_distribution_items.id')
                    ->on('identity_correction.correction_no', '=', 'latest_identity_correction_no.correction_no');
            })
            ->select('financial_v2_distribution_items.*')
            ->with(['distribution', 'beneficiary', 'latestIdentityCorrection.correctedBeneficiary'])
            ->orderByRaw("COALESCE({$snapshotValue('rw')}, '')")
            ->orderByRaw("COALESCE({$snapshotValue('rt')}, '')")
            ->orderByRaw("COALESCE({$snapshotValue('display_name')}, '')")
            ->when($input['q'] ?? null, fn ($query, $value) => $query->whereRaw("LOWER({$snapshotValue('display_name')}) LIKE ?", ['%'.mb_strtolower($value).'%']))
            ->when($input['rt'] ?? null, fn ($query, $value) => $query->whereRaw("{$snapshotValue('rt')} = ?", [$value]))
            ->when($input['rw'] ?? null, fn ($query, $value) => $query->whereRaw("{$snapshotValue('rw')} = ?", [$value]));
        $allItems = $distribution->items();
        $totalRecipients = (clone $allItems)->count();
        $operationalTotal = DecimalAmount::normalize((string) (clone $allItems)->sum('amount'));
        $filteredCount = (clone $itemsQuery)->count();
        $filteredTotal = DecimalAmount::normalize((string) (clone $itemsQuery)->sum('financial_v2_distribution_items.amount'));
        $groupRows = (clone $itemsQuery)
            ->reorder()
            ->select([])
            ->selectRaw("COALESCE({$snapshotValue('rt')}, '') as snapshot_rt")
            ->selectRaw("COALESCE({$snapshotValue('rw')}, '') as snapshot_rw")
            ->selectRaw("COALESCE({$snapshotValue('rt_coordinator_name')}, '') as snapshot_coordinator")
            ->selectRaw('COUNT(*) as recipient_count, COALESCE(SUM(financial_v2_distribution_items.amount), 0) as group_total')
            ->groupBy('snapshot_rt', 'snapshot_rw', 'snapshot_coordinator')->get();
        $groups = $groupRows->mapWithKeys(fn ($row): array => [
            $this->recipientGroupKey((string) $row->snapshot_rt, (string) $row->snapshot_rw, (string) $row->snapshot_coordinator) => [
                'rt' => (string) $row->snapshot_rt, 'rw' => (string) $row->snapshot_rw,
                'coordinator' => (string) $row->snapshot_coordinator, 'recipient_count' => (int) $row->recipient_count,
                'total' => DecimalAmount::normalize((string) $row->group_total),
            ],
        ]);
        $items = $itemsQuery->paginate(25)->withQueryString();
        $pageGroups = $items->getCollection()->groupBy(fn ($item): string => $this->recipientGroupKey(
            (string) data_get($item->effective_identity_snapshot, 'rt'), (string) data_get($item->effective_identity_snapshot, 'rw'),
            (string) data_get($item->effective_identity_snapshot, 'rt_coordinator_name')
        ));

        return view('masjid.mrj.guest.financial-v2.internal-ziswaf-distribution', compact(
            'entity', 'distribution', 'items', 'input', 'totalRecipients', 'operationalTotal', 'filteredCount', 'filteredTotal', 'reported', 'groups', 'pageGroups'
        ));
    }

    public function attachment(Request $request, FinancialTransaction $transaction, Attachment $attachment, string $disposition = 'view')
    {
        $entity = $this->entity();
        abort_unless($transaction->accounting_entity_id === $entity->id && $attachment->accounting_entity_id === $entity->id, 404);
        $permission = (new InternalZiswafScope($this->ledger))->permissions($entity->id, $this->fundScope->ids($entity), [$transaction->id])[$transaction->id] ?? [];
        abort_unless($permission['complete'] ?? false, 404);
        $linked = AttachmentLink::query()->where('accounting_entity_id', $entity->id)->where('attachment_id', $attachment->id)
            ->where('target_type', 'transaction')->where('target_id', $transaction->id)->where('status', 'active')->exists();
        abort_unless($linked && $attachment->status === 'active' && Storage::disk('local')->exists($attachment->storage_reference), 404);
        abort_unless(in_array($attachment->media_type, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true) || $disposition === 'download', 415);

        $response = $disposition === 'download'
            ? Storage::disk('local')->download($attachment->storage_reference, $attachment->original_filename)
            : response()->file(Storage::disk('local')->path($attachment->storage_reference), ['Content-Type' => $attachment->media_type, 'Content-Disposition' => 'inline']);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");

        return $response;
    }

    private function entity(): AccountingEntity
    {
        return AccountingEntity::query()->where('status', 'active')->findOrFail((string) config('financial_reporting.internal_ziswaf_dashboard.entity_id'));
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'friday_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:9998-12-31'],
            'friday_previous_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:9998-12-31'],
            'friday_current_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:9998-12-31', ...($request->filled('friday_previous_date') ? ['after_or_equal:friday_previous_date'] : [])],
            'from' => ['nullable', 'date_format:Y-m-d'], 'through' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'fund_id' => ['nullable', 'uuid'], 'program_id' => ['nullable', 'uuid'], 'category_id' => ['nullable', 'uuid'],
            'type' => ['nullable', 'string', 'max:40'], 'status' => ['nullable', Rule::in(['posted'])],
        ]);
    }

    private function summaryContext(array $input, bool $allTimeRunningBalance = false): array
    {
        $entity = $this->entity();
        $ziswafFundIds = $this->fundScope->ids($entity);
        $scopeDates = $this->ledger->ledger($entity->id, '9999-12-31')->whereIn('ledger.fund_id', $ziswafFundIds);
        $latest = (clone $scopeDates)->max('ledger.accounting_date') ?: now()->toDateString();
        $today = CarbonImmutable::today();
        $from = $input['from'] ?? $today->startOfMonth()->toDateString();
        $through = $input['through'] ?? $today->endOfMonth()->toDateString();
        if ($from > $through) {
            throw ValidationException::withMessages(['through' => 'Tanggal akhir laporan tidak boleh mendahului tanggal mulai.']);
        }
        $report = $this->reports->report($entity, $from, $through, $ziswafFundIds, $input + ['internal_ziswaf_scope' => true]);
        $positionReport = $this->publicReports->reportForEntity($entity, $from, $through);
        $reportFundIds = $report['funds'] === [] ? [] : collect($report['funds'])->pluck('fund_id')->all();
        $runningBalanceFrom = $allTimeRunningBalance
            ? ((clone $scopeDates)->min('ledger.accounting_date') ?: $latest)
            : $from;
        $runningBalanceThrough = $allTimeRunningBalance ? $latest : $through;
        $runningBalance = $this->runningBalances->report(
            $entity,
            $runningBalanceFrom,
            $runningBalanceThrough,
            $reportFundIds,
            $input['type'] ?? null,
            true,
        );
        $runningBalance['rows'] = (new InternalZiswafScope($this->ledger))->redactRows($entity->id, $ziswafFundIds, $runningBalance['rows']);
        $allocation = DecimalAmount::sum(collect($report['programs'])->pluck('allocation'));
        $realization = DecimalAmount::sum(collect($report['programs'])->pluck('realization'));

        return [
            'entity' => $entity,
            'latest' => $latest,
            'from' => $from,
            'through' => $through,
            'report' => $report,
            'positionReport' => $positionReport,
            'runningBalance' => $runningBalance,
            'runningBalanceFrom' => $runningBalanceFrom,
            'allocation' => $allocation,
            'realization' => $realization,
            'remainingAllocation' => DecimalAmount::subtract($allocation, $realization),
        ];
    }

    private function options(AccountingEntity $entity): array
    {
        $options = $this->financialReports->filterOptions($entity->id);
        $ziswafFundIds = $this->fundScope->ids($entity);
        $options['funds'] = collect($options['funds'])
            ->filter(fn (array $fund): bool => in_array($fund['id'], $ziswafFundIds, true))
            ->values()
            ->all();
        $options['types'] = TransactionType::query()->where('accounting_entity_id', $entity->id)->orderBy('code')->get(['code', 'name'])
            ->map(fn ($type) => ['id' => $type->code, 'label' => $type->name])->all();

        return $options;
    }

    private function recipientGroupKey(string $rt, string $rw, string $coordinator): string
    {
        return mb_strtolower(trim($rw))."\x1F".mb_strtolower(trim($rt))."\x1F".mb_strtolower(trim($coordinator));
    }
}
