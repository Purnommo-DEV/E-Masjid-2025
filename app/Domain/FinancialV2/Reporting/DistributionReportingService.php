<?php

namespace App\Domain\FinancialV2\Reporting;

use App\Models\FinancialV2\Distribution;

use App\Domain\FinancialV2\DecimalAmount;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Aggregate DTOs only: never select recipient identity or operational notes. */
final class DistributionReportingService
{
    public function __construct(
        private readonly PostedLedgerQuery $ledger,
        private readonly FinancialReportDefinitions $definitions,
        private readonly DistributionCorrectionReadService $distributionCorrections,
    ) {}

    /**
     * Unfiltered operational scope for one Entity. Page-level report filters
     * intentionally do not enter this read model.
     */
    public function operationalScope(string $entityId, array $fundIds, bool $restricted = false): array
    {
        $bounds = Distribution::operationalTable()
            ->where('accounting_entity_id', $entityId)
            ->selectRaw('MIN(starts_on) as starts_on, MAX(ends_on) as ends_on')
            ->first();

        if ($bounds === null || $bounds->starts_on === null || $bounds->ends_on === null) {
            return ['events' => [], 'programs' => [], 'regions' => [], 'unique_beneficiaries' => 0, 'distribution_events' => 0];
        }

        $latestAccountingDate = $this->ledger->latestAccountingDate($entityId);
        $through = max((string) $bounds->ends_on, (string) ($latestAccountingDate ?: $bounds->ends_on));

        return $this->report($entityId, (string) $bounds->starts_on, $through, $fundIds, restricted: $restricted);
    }

    public function report(string $entityId, string $from, string $through, array $fundIds, ?string $programId = null, bool $public = false, bool $fundFiltered = false, bool $restricted = false): array
    {
        $itemTotals = DB::table('financial_v2_distribution_items')->select('distribution_id')
            ->selectRaw('COUNT(*) as recipient_count, SUM(amount) as operational_total')->groupBy('distribution_id');
        $events = Distribution::operationalTable('distribution')
            ->join('financial_v2_programs as program', 'program.id', '=', 'distribution.program_id')
            ->leftJoinSub($itemTotals, 'items', fn ($j) => $j->on('items.distribution_id', '=', 'distribution.id'))
            ->leftJoin('financial_v2_fund_realizations as realization', 'realization.id', '=', 'distribution.realization_id')
            ->leftJoin('financial_v2_transactions as transaction', 'transaction.id', '=', 'realization.transaction_id')
            ->where('distribution.accounting_entity_id', $entityId)
            ->when($restricted, fn ($query) => $query->where('program.accounting_entity_id', $entityId))
            ->where('distribution.starts_on', '<=', $through)->where('distribution.ends_on', '>=', $from)
            ->when($programId, fn ($q) => $q->where('distribution.program_id', $programId))
            ->select('distribution.id', 'distribution.program_id', 'distribution.realization_id', 'program.name as program_name', 'distribution.period_label', 'distribution.starts_on', 'distribution.ends_on', 'distribution.status', 'items.recipient_count', 'items.operational_total', 'transaction.id as transaction_id', 'transaction.status as financial_status', 'transaction.gross_amount', 'realization.status as realization_status')
            ->orderBy('distribution.starts_on')->orderBy('distribution.id')->get();

        $effectiveRealizationIds = $this->distributionCorrections->verifiedEffectiveRealizationIds(
            $entityId,
            $events->pluck('id')->all(),
        );
        $realizationFacts = DB::table('financial_v2_fund_realizations as realization')
            ->join('financial_v2_transactions as transaction', 'transaction.id', '=', 'realization.transaction_id')
            ->where('transaction.accounting_entity_id', $entityId)
            ->whereIn('realization.id', $events->map(
                fn (object $event): string => (string) ($effectiveRealizationIds->get($event->id) ?? $event->realization_id)
            )->filter()->unique()->all())
            ->get([
                'realization.id', 'realization.status as realization_status',
                'transaction.id as transaction_id', 'transaction.status as financial_status', 'transaction.gross_amount',
            ])->keyBy('id');
        $events->each(function (object $event) use ($effectiveRealizationIds, $realizationFacts): void {
            $effectiveRealizationId = $effectiveRealizationIds->get($event->id) ?? $event->realization_id;
            $fact = $realizationFacts->get($effectiveRealizationId);
            if ($fact === null) {
                return;
            }

            $event->transaction_id = $fact->transaction_id;
            $event->financial_status = $fact->financial_status;
            $event->gross_amount = $fact->gross_amount;
            $event->realization_status = $fact->realization_status;
        });
        $permissions = $restricted
            ? (new InternalZiswafScope($this->ledger))->permissions($entityId, $fundIds, $events->pluck('transaction_id')->filter()->all())
            : [];

        // Same expense/type source as canonical programExpenseFunding, never item amounts as actuals.
        // A Distribution selected by its operational period may be backed by an
        // accounting-date replacement before $from. Its linked realization is
        // therefore cumulative through $through, while still constrained to
        // the one verified effective transaction resolved above.
        $factTransaction = $restricted ? 'COALESCE(original_transaction.id, financial_transaction.id)' : 'financial_transaction.id';
        $facts = $this->ledger->ledger($entityId, $through)
            ->join('financial_v2_accounts as account', 'account.id', '=', 'ledger.account_id')
            ->where('account.account_class', 'expense')
            ->when($restricted,
                fn ($query) => $query->whereIn(DB::raw('COALESCE(original_transaction_type.code, transaction_type.code)'), $this->definitions->cashOutTypes()),
                fn ($query) => $query->whereIn('transaction_type.code', $this->definitions->cashOutTypes()))
            ->whereIn(DB::raw($factTransaction), $events->pluck('transaction_id')->filter())
            ->select('ledger.program_id', 'ledger.fund_id')
            ->selectRaw($factTransaction.' as transaction_id')
            ->selectRaw('SUM(ledger.signed_amount) as actual_amount')
            ->groupBy(DB::raw($factTransaction), 'ledger.program_id', 'ledger.fund_id')->get()->groupBy('transaction_id');
        $splits = DB::table('financial_v2_transaction_splits')->whereIn('transaction_id', $events->pluck('transaction_id')->filter())
            ->select('transaction_id', 'program_id', 'fund_id', 'split_amount')->get()->groupBy('transaction_id');

        $acceptedIds = [];
        $rows = [];
        foreach ($events as $event) {
            // Recipient snapshots, totals, and documents are indivisible. A
            // restricted grant may only see an entirely in-scope posted event.
            if ($restricted && ! ($permissions[$event->transaction_id]['complete'] ?? false)) {
                continue;
            }
            $parts = $splits->get($event->transaction_id, collect());
            $inScope = $parts->isNotEmpty() && $parts->every(fn ($part) => $part->program_id === $event->program_id && in_array($part->fund_id, $fundIds, true));
            if (($public || $fundFiltered) && ! $inScope) {
                continue;
            }
            $ledgerRows = $facts->get($event->transaction_id, collect());
            $actual = DecimalAmount::sum($ledgerRows->pluck('actual_amount'));
            $operational = DecimalAmount::normalize((string) ($event->operational_total ?? 0));
            $posted = $event->status === 'finalized' && ($restricted || ($event->financial_status === 'posted' && $event->realization_status === 'recorded'))
                && $inScope && $ledgerRows->isNotEmpty() && (int) $event->recipient_count > 0
                && $ledgerRows->every(fn ($row) => $row->program_id === $event->program_id && in_array($row->fund_id, $fundIds, true))
                && DecimalAmount::equals($actual, $operational) && DecimalAmount::equals($actual, (string) $event->gross_amount)
                && DecimalAmount::equals($operational, DecimalAmount::sum($parts->pluck('split_amount')));
            if ($public && ! $posted) {
                continue;
            }
            $acceptedIds[] = $event->id;
            $row = ['program_id' => $event->program_id, 'program_name' => $event->program_name, 'period' => $event->period_label,
                'from' => $event->starts_on, 'through' => $event->ends_on, 'recipient_count' => (int) $event->recipient_count,
                'actual_amount' => $posted ? $actual : '0.00'];
            if (! $public) {
                $row += ['distribution_id' => $event->id, 'operational_total' => $operational, 'operational_status' => $event->status, 'financial_status' => $event->financial_status ?? 'unposted'];
            }
            if ($restricted) {
                $row['effective_realization_id'] = $effectiveRealizationIds->get($event->id) ?? $event->realization_id;
            }
            $rows[] = $row;
        }
        $latestCorrectionNumbers = DB::table('financial_v2_distribution_item_identity_corrections')
            ->select('distribution_item_id')->selectRaw('MAX(correction_no) as correction_no')->groupBy('distribution_item_id');
        $unique = DB::table('financial_v2_distribution_items as item')
            ->joinSub(Distribution::query()->select('financial_v2_distributions.*'), 'distribution', 'distribution.id', '=', 'item.distribution_id')
            ->leftJoinSub($latestCorrectionNumbers, 'latest_identity_correction_no', fn ($join) => $join->on('latest_identity_correction_no.distribution_item_id', '=', 'item.id'))
            ->leftJoin('financial_v2_distribution_item_identity_corrections as identity_correction', function (JoinClause $join): void {
                $join->on('identity_correction.distribution_item_id', '=', 'item.id')
                    ->on('identity_correction.correction_no', '=', 'latest_identity_correction_no.correction_no');
            })
            ->whereIn('distribution.id', $acceptedIds);
        $effectiveRecipientKey = 'COALESCE(identity_correction.corrected_recipient_key, item.recipient_key)';
        $byProgram = (clone $unique)->select('distribution.program_id')->selectRaw("COUNT(DISTINCT {$effectiveRecipientKey}) as unique_beneficiaries")->groupBy('distribution.program_id')->pluck('unique_beneficiaries', 'program_id');
        $programs = collect($rows)->groupBy('program_id')->map(fn ($group, $id) => [
            'program_id' => $id, 'program_name' => $group->first()['program_name'], 'distribution_events' => $group->count(),
            'unique_beneficiaries' => (int) $byProgram->get($id, 0), 'actual_amount' => DecimalAmount::sum($group->pluck('actual_amount')),
        ] + ($public ? [] : ['operational_total' => DecimalAmount::sum($group->pluck('operational_total'))]))->values()->all();

        $regions = DB::table('financial_v2_distribution_items as item')
            ->joinSub(Distribution::query()->select('financial_v2_distributions.*'), 'distribution', 'distribution.id', '=', 'item.distribution_id')
            ->leftJoinSub($latestCorrectionNumbers, 'latest_identity_correction_no', fn ($join) => $join->on('latest_identity_correction_no.distribution_item_id', '=', 'item.id'))
            ->leftJoin('financial_v2_distribution_item_identity_corrections as identity_correction', function (JoinClause $join): void {
                $join->on('identity_correction.distribution_item_id', '=', 'item.id')
                    ->on('identity_correction.correction_no', '=', 'latest_identity_correction_no.correction_no');
            })
            ->leftJoin('financial_v2_counterparties as beneficiary', function (JoinClause $join): void {
                $join->whereRaw('beneficiary.id = COALESCE(identity_correction.corrected_beneficiary_id, item.beneficiary_id)')
                    ->on('beneficiary.accounting_entity_id', '=', 'distribution.accounting_entity_id');
            })
            ->whereIn('distribution.id', $acceptedIds)
            ->orderByDesc('distribution.ends_on')
            ->orderByDesc('item.created_at')
            ->orderByDesc('item.id')
            ->get([
                DB::raw("{$effectiveRecipientKey} as recipient_key"),
                DB::raw('COALESCE(identity_correction.corrected_identity_snapshot, item.identity_snapshot) as identity_snapshot'),
                'beneficiary.id as master_id',
                'beneficiary.rt as master_rt',
                'beneficiary.rw as master_rw',
                'beneficiary.rt_coordinator_name as master_coordinator',
            ])
            ->map(function (object $item) use ($public): array {
                $snapshot = json_decode((string) $item->identity_snapshot, true) ?: [];
                $usesMaster = $item->master_id !== null;

                return [
                    'recipient_key' => $item->recipient_key,
                    // Sebaran is a current master-data aggregate. Keep the
                    // immutable snapshot only as the source for recipients
                    // that intentionally have no beneficiary master record.
                    'rt' => (string) ($usesMaster ? $item->master_rt : ($snapshot['rt'] ?? '')),
                    'rw' => (string) ($usesMaster ? $item->master_rw : ($snapshot['rw'] ?? '')),
                    'coordinator' => $public ? null : (string) ($usesMaster ? $item->master_coordinator : ($snapshot['rt_coordinator_name'] ?? '')),
                ];
            })
            // One recipient may occur in several Distribution periods. The
            // stable key prevents the same person inflating multiple regions.
            ->unique('recipient_key')
            ->groupBy(fn (array $row): string => json_encode([$row['rt'], $row['rw'], $row['coordinator']]))
            ->map(function (Collection $group) use ($public): array {
                $row = ['rt' => $group->first()['rt'], 'rw' => $group->first()['rw'], 'recipient_count' => $group->pluck('recipient_key')->unique()->count()];

                return $public ? $row : $row + ['coordinator' => $group->first()['coordinator']];
            })->values()->all();

        $uniqueBeneficiaries = (int) (clone $unique)->selectRaw("COUNT(DISTINCT {$effectiveRecipientKey}) as aggregate")->value('aggregate');

        return ['events' => $rows, 'programs' => $programs, 'regions' => $regions, 'unique_beneficiaries' => $uniqueBeneficiaries, 'distribution_events' => count($rows)];
    }
}
