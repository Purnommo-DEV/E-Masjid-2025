<?php

namespace App\Domain\FinancialV2\Reporting;

use App\Domain\FinancialV2\DecimalAmount as Amount;
use App\Models\FinancialV2\AccountingEntity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only Friday snapshots; dates are ledger accounting dates in Jakarta. */
final class FridayZiswafReportService
{
    public function __construct(
        private readonly FinancialReportService $reports,
        private readonly ZiswafFundScope $scope,
        private readonly PostedLedgerQuery $ledger,
        private readonly FundFinancialAccountCompositionReadService $composition,
        private readonly DistributionReportingService $distributions,
        private readonly FinancialReportDefinitions $definitions,
    ) {}

    public function period(?string $date = null): array
    {
        $now = CarbonImmutable::now('Asia/Jakarta');
        $selected = $date ? CarbonImmutable::parse($date, 'Asia/Jakarta') : $now;
        $friday = $selected->startOfDay()->addDays((CarbonImmutable::FRIDAY - $selected->dayOfWeek + 7) % 7);
        $previous = $friday->subWeek();
        $asOf = $friday->min($now->startOfDay());

        return [
            'friday' => $friday->toDateString(),
            'previous' => $previous->toDateString(),
            'from' => $previous->addDay()->toDateString(),
            'as_of' => $asOf->toDateString(),
            'opening_as_of' => $previous->min($asOf)->toDateString(),
            'previous_week' => $friday->subWeek()->toDateString(),
            'next_week' => $friday->addWeek()->toDateString(),
            'future' => $previous->greaterThanOrEqualTo($now->startOfDay()),
            'partial' => $friday->greaterThan($now->startOfDay()),
            'updated_at' => $now->format('d/m/Y H:i').' WIB',
        ];
    }

    public function report(AccountingEntity $entity, ?string $date = null): array
    {
        return DB::transaction(function () use ($entity, $date): array {
            $period = $this->period($date);
            $funds = $this->scope->funds($entity);
            $ids = $funds->pluck('id')->all();
            $empty = $period['from'] > $period['as_of'];
            $from = $empty ? $period['as_of'] : $period['from'];
            $canonical = $ids === [] ? ['rows' => [], 'account_composition' => []]
                : $this->reports->report('ziswaf', $entity->id, $from, $period['as_of'])['data'];
            $balances = collect($canonical['rows'])->keyBy('fund_id');
            $rows = $funds->map(function ($fund) use ($balances, $empty): array {
                $row = $balances->get($fund->id, []);
                $closing = $row['fund_balance'] ?? '0.00';
                $opening = $empty ? $closing : ($row['opening_fund_balance'] ?? '0.00');

                return [
                    'id' => $fund->id, 'name' => $fund->name,
                    'opening' => $opening, 'closing' => $closing,
                    'income' => $empty ? '0.00' : ($row['receipts'] ?? '0.00'),
                    'expense' => $empty ? '0.00' : ($row['expenses'] ?? '0.00'),
                    'change' => Amount::subtract($closing, $opening),
                    'transfer' => $empty ? '0.00' : Amount::subtract($row['transfer_in'] ?? '0.00', $row['transfer_out'] ?? '0.00'),
                ];
            })->all();
            $totals = [];
            foreach (['opening', 'closing', 'income', 'expense', 'change'] as $key) {
                $totals[$key] = Amount::sum(array_column($rows, $key));
            }
            $totals['difference'] = Amount::subtract($totals['closing'], Amount::subtract(Amount::add($totals['opening'], $totals['income']), $totals['expense']));
            $accounts = collect($canonical['account_composition'])->whereIn('fund_id', $ids)
                ->groupBy('financial_account_id')->map(fn ($items): array => [
                    'name' => $items->first()['financial_account_name'],
                    'balance' => Amount::sum($items->pluck('liquidity_balance')),
                ])->values()->all();
            $openingAccounts = $empty || $ids === [] ? $accounts : $this->composition->composition($entity->id, $period['opening_as_of'])
                ->whereIn('fund_id', $ids)->groupBy('financial_account_id')->map(fn ($items): array => [
                    'name' => $items->first()->financial_account_name,
                    'balance' => Amount::sum($items->pluck('balance')),
                ])->values()->all();
            $totals['liquidity_difference'] = Amount::subtract($totals['closing'], Amount::sum(array_column($accounts, 'balance')));
            $totals['opening_liquidity_difference'] = Amount::subtract($totals['opening'], Amount::sum(array_column($openingAccounts, 'balance')));
            $transactions = $empty || $ids === [] ? [] : $this->transactions($entity, $ids, $from, $period['as_of']);
            $hasEvents = ! $empty && $ids !== [] && DB::table('financial_v2_distributions')
                ->where('accounting_entity_id', $entity->id)->where('starts_on', '<=', $period['as_of'])->where('ends_on', '>=', $from)->exists();
            $events = $hasEvents ? $this->distributions->report($entity->id, $from, $period['as_of'], $ids, null, false, false, true)['events'] : [];
            $report = compact('period', 'rows', 'totals', 'accounts', 'openingAccounts', 'transactions', 'events');
            $report['whatsapp'] = $this->whatsapp($report);

            return $report;
        });
    }

    private function transactions(AccountingEntity $entity, array $ids, string $from, string $through): array
    {
        $feed = $this->reports->fundMovementsForFunds($entity->id, $from, $through, $ids);
        $rows = collect($feed['rows'])->groupBy('journal_id')->map(function ($lines): array {
            $first = $lines->first();
            $delta = Amount::sum($lines->pluck('fund_balance_delta'));
            $type = $first['transaction_type_code'];
            $kind = in_array($type, $this->definitions->cashInTypes(), true) ? 'Pemasukan'
                : (in_array($type, $this->definitions->cashOutTypes(), true) ? 'Pengeluaran' : 'Transfer / penyesuaian');

            return [
                'transaction_id' => $first['transaction_id'], 'date' => $first['accounting_date'],
                'description' => $first['description'], 'fund' => $lines->pluck('fund_name')->unique()->join(', '),
                'kind' => $kind, 'delta' => $delta,
            ];
        })->values()->all();
        $rows = (new InternalZiswafScope($this->ledger))->redactRows($entity->id, $ids, $rows);
        // Only scoped liquidity lines supply custody names, including both sides of a bank/cash transfer.
        $sources = $this->ledger->ledger($entity->id, $through)
            ->join('financial_v2_financial_accounts as source_account', 'source_account.id', '=', 'ledger.financial_account_id')
            ->where('ledger.accounting_date', '>=', $from)->whereIn('ledger.fund_id', $ids)
            ->get(['financial_transaction.id as transaction_id', 'source_account.name'])->groupBy('transaction_id');

        return array_map(function (array $row) use ($sources): array {
            $row['sources'] = ($sources->get($row['transaction_id']) ?? collect())->pluck('name')->unique()->join(', ');

            return $row;
        }, $rows);
    }

    private function whatsapp(array $report): string
    {
        $rp = fn (string $value): string => Amount::formatIndonesian($value, true);
        $date = fn (string $value): string => CarbonImmutable::parse($value)->locale('id')->translatedFormat('d F Y');
        $blocks = [];
        foreach ([['Pekan Kemarin', 'opening', 'opening_as_of', 'openingAccounts'], ['Hari Ini', 'closing', 'as_of', 'accounts']] as [$label, $key, $dateKey, $accountsKey]) {
            $lines = ['('.$label.')', 'Per '.$date($report['period'][$dateKey])];
            foreach ($report['rows'] as $row) {
                $lines[] = '• '.$row['name'].': '.$rp($row[$key]);
            }
            $lines[] = '*Total Saldo: '.$rp($report['totals'][$key]).'*';
            foreach ($report[$accountsKey] as $account) {
                if (! Amount::equals($account['balance'], '0.00')) {
                    $lines[] = '• '.$account['name'].': '.$rp($account['balance']);
                }
            }
            $blocks[] = implode("\n", $lines);
        }
        $narrative = 'Jadi pekan kemarin total saldo sebesar '.$rp($report['totals']['opening']);
        if (! Amount::equals($report['totals']['income'], '0.00')) {
            $narrative .= ', kemudian terdapat pemasukan sebesar '.$rp($report['totals']['income']);
        }
        $narrative .= ' dan pengeluaran sebesar '.$rp($report['totals']['expense']);
        $details = [];
        foreach ($report['transactions'] as $row) {
            $details[] = $date($row['date']).' — '.$row['kind'].': '.$row['description'].'; '.$row['fund'].'; perubahan saldo '.$rp($row['delta']).($row['sources'] ? ' ('.$row['sources'].')' : '');
        }
        $blocks[] = $narrative.($details ? " (\n".implode(";\n", $details)."\n)" : ' (tidak ada transaksi pada periode ini)').'.';
        foreach (['difference' => 'Selisih rekonsiliasi dana', 'liquidity_difference' => 'Selisih saldo akhir dana dengan bank/kas', 'opening_liquidity_difference' => 'Selisih saldo awal dana dengan bank/kas'] as $key => $label) {
            if (! Amount::equals($report['totals'][$key], '0.00')) {
                $blocks[] = '*Peringatan: '.$label.' '.$rp($report['totals'][$key]).'. Periksa transfer antar cakupan, saldo pembukaan, atau penyesuaian ledger.*';
            }
        }
        $blocks[] = '*Saldo akhir sampai hari ini: '.$rp($report['totals']['closing']).'*';
        $blocks[] = 'Posisi per '.$date($report['period']['as_of']).'; berdasarkan tanggal akuntansi posted. Batas periode: setelah '.$date($report['period']['previous']).' sampai '.$date($report['period']['friday']).' (WIB).';

        return implode("\n\n", $blocks);
    }
}
