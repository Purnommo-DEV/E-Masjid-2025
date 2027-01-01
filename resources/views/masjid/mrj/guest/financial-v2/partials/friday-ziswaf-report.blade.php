@php
    $friday = $fridayReport;
    $weeklyDate = static fn (string $date): string => \Carbon\CarbonImmutable::parse($date)->locale('id')->translatedFormat('d M Y');
    $weeklyMoney = static fn (string $amount): string => \App\Domain\FinancialV2\DecimalAmount::formatIndonesian($amount, true);
    $weeklyQuery = request()->only(['from', 'through', 'fund_id', 'program_id', 'category_id', 'type', 'status']);
    $previousWeekQuery = $friday['period']['custom'] ? [
        'friday_previous_date' => \Carbon\CarbonImmutable::parse($friday['period']['previous'])->subWeek()->toDateString(),
        'friday_current_date' => \Carbon\CarbonImmutable::parse($friday['period']['current'])->subWeek()->toDateString(),
    ] : ['friday_date' => $friday['period']['previous_week']];
    $nextWeekQuery = $friday['period']['custom'] ? [
        'friday_previous_date' => \Carbon\CarbonImmutable::parse($friday['period']['previous'])->addWeek()->toDateString(),
        'friday_current_date' => \Carbon\CarbonImmutable::parse($friday['period']['current'])->addWeek()->toDateString(),
    ] : ['friday_date' => $friday['period']['next_week']];
@endphp
<section id="laporan-jumat" class="min-w-0 scroll-mt-24 overflow-hidden rounded-2xl border border-emerald-100 bg-white shadow-sm" aria-labelledby="friday-report-title" data-friday-report>
    <div class="flex flex-col gap-4 border-b border-emerald-100 bg-emerald-50/50 p-5 sm:flex-row sm:items-start sm:justify-between sm:p-6">
        <div class="min-w-0">
            <p class="text-xs font-bold uppercase tracking-[.18em] text-emerald-700">Laporan mingguan otomatis</p>
            <h2 id="friday-report-title" class="mt-1 text-xl font-extrabold text-emerald-950 sm:text-2xl">Laporan Jumat ZISWAF</h2>
            <p class="mt-2 text-sm font-semibold text-slate-700">{{ $weeklyDate($friday['period']['previous']) }} – {{ $weeklyDate($friday['period']['current']) }} · {{ $friday['period']['custom'] ? 'Tanggal pilihan' : 'Jumat ke Jumat' }}</p>
            <p class="mt-1 text-xs leading-5 text-slate-500">Saldo per akhir hari (WIB). Transaksi dihitung setelah tanggal saldo sebelumnya hingga tanggal saldo terkini. Filter dashboard lainnya tidak membatasi card ini.</p>
        </div>
        <div class="shrink-0">
            <button type="button" data-copy-friday class="inline-flex min-h-11 w-full items-center justify-center rounded-xl bg-emerald-700 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-600 focus:ring-offset-2 sm:w-auto">Salin Laporan WhatsApp</button>
            <p data-copy-status role="status" aria-live="polite" class="mt-2 max-w-xs text-sm text-emerald-800"></p>
        </div>
    </div>
    <div class="space-y-5 p-5 sm:p-6">
        <form action="{{ route('internal.ziswaf.dashboard') }}#laporan-jumat" method="get" class="flex flex-wrap items-end gap-3">
            @foreach($weeklyQuery as $key => $value)
                @if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
            @endforeach
            <a aria-label="Laporan Jumat pekan sebelumnya" href="{{ route('internal.ziswaf.dashboard', array_merge($weeklyQuery, $previousWeekQuery)) }}#laporan-jumat" class="inline-flex min-h-11 items-center rounded-xl border border-slate-200 px-3 text-sm font-semibold text-emerald-800 hover:bg-emerald-50">← Sebelumnya</a>
            <div class="min-w-0 basis-full sm:basis-auto sm:flex-none"><label for="friday-previous-date" class="mb-1 block text-xs font-bold text-slate-600">Tanggal saldo sebelumnya</label><input id="friday-previous-date" name="friday_previous_date" type="date" required value="{{ $friday['period']['previous'] }}" class="min-h-11 w-full rounded-xl border-slate-300 text-sm focus:border-emerald-600 focus:ring-emerald-600"></div>
            <div class="min-w-0 basis-full sm:basis-auto sm:flex-none"><label for="friday-current-date" class="mb-1 block text-xs font-bold text-slate-600">Tanggal saldo terkini</label><input id="friday-current-date" name="friday_current_date" type="date" required value="{{ $friday['period']['custom'] ? $friday['period']['current'] : $friday['period']['as_of'] }}" class="min-h-11 w-full rounded-xl border-slate-300 text-sm focus:border-emerald-600 focus:ring-emerald-600"></div>
            <button class="min-h-11 rounded-xl border border-emerald-200 bg-emerald-50 px-4 text-sm font-bold text-emerald-800">Lihat</button>
            <a aria-label="Laporan Jumat pekan berikutnya" href="{{ route('internal.ziswaf.dashboard', array_merge($weeklyQuery, $nextWeekQuery)) }}#laporan-jumat" class="inline-flex min-h-11 items-center rounded-xl border border-slate-200 px-3 text-sm font-semibold text-emerald-800 hover:bg-emerald-50">Berikutnya →</a>
            <a href="{{ route('internal.ziswaf.dashboard', $weeklyQuery) }}#laporan-jumat" class="inline-flex min-h-11 items-center px-2 text-sm font-semibold text-emerald-700 underline underline-offset-4">Pekan berjalan (default)</a>
        </form>
        <p class="rounded-xl bg-slate-50 px-4 py-3 text-xs leading-5 text-slate-600">
            @if($friday['period']['future'])
                Tanggal pilihan belum tercapai. Kedua posisi dibatasi sampai {{ $weeklyDate($friday['period']['as_of']) }}; transaksi mendatang tidak diproyeksikan.
            @elseif($friday['period']['partial'])
                Saldo dibatasi sampai {{ $weeklyDate($friday['period']['as_of']) }}, diperbarui {{ $friday['period']['updated_at'] }}.
            @else
                Saldo sebelumnya per {{ $weeklyDate($friday['period']['opening_as_of']) }} dan saldo terkini per {{ $weeklyDate($friday['period']['as_of']) }}, termasuk seluruh transaksi pada masing-masing tanggal.
            @endif
            Dasar saldo: tanggal akuntansi transaksi posted, bukan tanggal input.
            @if($friday['latestAccountingDate']) Pencatatan terakhir dalam cakupan sampai {{ $weeklyDate($friday['latestAccountingDate']) }}.@endif
        </p>
        @if(!$friday['period']['future'] && count($friday['transactions']) === 0 && \App\Domain\FinancialV2\DecimalAmount::equals($friday['totals']['change'], '0.00'))
            <p class="text-sm leading-6 text-slate-600">Kedua saldo sama karena tidak ada transaksi posted setelah {{ $weeklyDate($friday['period']['opening_as_of']) }} sampai {{ $weeklyDate($friday['period']['as_of']) }} dalam cakupan ZISWAF.</p>
        @endif
        <dl class="grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
            @foreach(['opening' => 'Total saldo sebelumnya', 'closing' => 'Total saldo terkini', 'income' => 'Total pemasukan', 'expense' => 'Total pengeluaran', 'change' => 'Perubahan saldo'] as $key => $label)
                <div class="min-w-0 rounded-xl border border-emerald-100 bg-emerald-50/30 p-4"><dt class="text-xs font-semibold text-slate-600">{{ $label }}</dt><dd class="mt-2 break-words text-lg font-extrabold tabular-nums text-emerald-950">{{ $weeklyMoney($friday['totals'][$key]) }}</dd></div>
            @endforeach
        </dl>
        @foreach(['difference' => 'Saldo awal + pemasukan − pengeluaran berbeda dari saldo akhir.', 'liquidity_difference' => 'Saldo akhir dana berbeda dari total bank/kas.', 'opening_liquidity_difference' => 'Saldo awal dana berbeda dari total bank/kas sebelumnya.'] as $key => $message)
            @if(!\App\Domain\FinancialV2\DecimalAmount::equals($friday['totals'][$key], '0.00'))
                <p role="alert" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"><strong>Periksa rekonsiliasi: {{ $weeklyMoney($friday['totals'][$key]) }}.</strong> {{ $message }} Periksa saldo pembukaan, transfer antar cakupan, dan penyesuaian ledger.</p>
            @endif
        @endforeach
        <p class="text-xs leading-5 text-slate-500">Rekonsiliasi: {{ $weeklyMoney($friday['totals']['opening']) }} + {{ $weeklyMoney($friday['totals']['income']) }} − {{ $weeklyMoney($friday['totals']['expense']) }} = {{ $weeklyMoney(\App\Domain\FinancialV2\DecimalAmount::subtract(\App\Domain\FinancialV2\DecimalAmount::add($friday['totals']['opening'], $friday['totals']['income']), $friday['totals']['expense'])) }}. Transfer internal tidak menambah pemasukan atau pengeluaran.</p>
        <x-horizontal-scroll-table label="Perbandingan saldo dana laporan Jumat">
            <table class="w-full min-w-[48rem] text-left text-sm">
                <caption class="sr-only">Saldo per {{ $weeklyDate($friday['period']['opening_as_of']) }} dibandingkan {{ $weeklyDate($friday['period']['as_of']) }}</caption>
                <thead class="bg-slate-50 text-xs text-slate-500"><tr><th class="px-4 py-3">Kategori dana</th><th class="px-4 py-3 text-right">{{ $weeklyDate($friday['period']['opening_as_of']) }}</th><th class="px-4 py-3 text-right">{{ $weeklyDate($friday['period']['as_of']) }}</th><th class="px-4 py-3 text-right">Perubahan</th><th class="px-4 py-3 text-right">Transfer antar dana (neto)</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($friday['rows'] as $row)
                        <tr><th scope="row" class="px-4 py-3 font-semibold text-slate-700">{{ $row['name'] }}</th>@foreach(['opening', 'closing', 'change', 'transfer'] as $key)<td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ $weeklyMoney($row[$key]) }}</td>@endforeach</tr>
                    @empty
                        <tr><td colspan="5" class="p-4 text-center text-slate-500">Tidak ada kategori dengan saldo atau aktivitas pada kedua tanggal ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </x-horizontal-scroll-table>
        @if($friday['hiddenFundCount'])<p class="text-xs text-slate-500">{{ $friday['hiddenFundCount'] }} kategori bersaldo nol pada kedua tanggal dan tanpa aktivitas disembunyikan. Total saldo tetap mencakup seluruh dana ZISWAF.</p>@endif
        <div class="grid gap-3 sm:grid-cols-2">
            @foreach(['openingAccounts' => 'Bank/kas sebelumnya', 'accounts' => 'Bank/kas terkini'] as $key => $label)
                <div class="min-w-0 rounded-xl bg-slate-50 p-4"><h3 class="text-xs font-bold text-slate-600">{{ $label }}</h3><dl class="mt-2 space-y-2 text-sm">@forelse($friday[$key] as $account)<div class="flex flex-wrap justify-between gap-2"><dt class="break-words">{{ $account['name'] }}</dt><dd class="font-semibold tabular-nums">{{ $weeklyMoney($account['balance']) }}</dd></div>@empty<p class="text-slate-500">Belum ada saldo bank/kas.</p>@endforelse</dl></div>
            @endforeach
        </div>
        <details class="group rounded-xl border border-slate-200">
            <summary class="cursor-pointer px-4 py-4 text-sm font-bold text-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-600">Rincian transaksi &amp; penyaluran <span class="font-normal text-slate-500">({{ count($friday['transactions']) }} transaksi · {{ count($friday['events']) }} penyaluran)</span></summary>
            <div class="ziswaf-card-scroll space-y-4 overflow-y-auto border-t border-slate-100 p-4">
                @forelse($friday['transactions'] as $transaction)
                    <article class="min-w-0 rounded-xl bg-slate-50 p-4 text-sm"><div class="flex flex-wrap justify-between gap-2"><p class="font-semibold text-emerald-800">{{ $weeklyDate($transaction['date']) }} · {{ $transaction['kind'] }}</p><span class="font-bold tabular-nums">{{ $weeklyMoney($transaction['delta']) }}</span></div><p class="mt-2 break-words font-semibold">{{ $transaction['description'] }}</p><p class="mt-1 break-words text-xs text-slate-500">{{ $transaction['fund'] }}@if($transaction['sources']) · {{ $transaction['sources'] }}@endif</p></article>
                @empty
                    <p class="text-sm text-slate-500">Tidak ada transaksi pada periode ini.</p>
                @endforelse
                @foreach($friday['events'] as $event)
                    <article class="rounded-xl border border-emerald-100 p-4 text-sm"><h3 class="font-bold text-emerald-900">{{ $event['program_name'] }} · {{ $event['period'] }}</h3><p class="mt-1 text-slate-500">{{ $event['recipient_count'] }} penerima · Actual tertaut {{ $weeklyMoney($event['actual_amount']) }}</p><a class="mt-2 inline-flex min-h-11 items-center font-semibold text-emerald-700 underline" href="{{ route('internal.ziswaf.distributions.show', $event['distribution_id']) }}">Rincian penyaluran</a></article>
                @endforeach
                <p class="text-xs text-slate-500">Penyaluran menjelaskan transaksi tertaut; nominalnya tidak ditambahkan lagi ke pengeluaran.</p>
            </div>
        </details>
        <textarea data-friday-text hidden readonly aria-label="Teks laporan WhatsApp">{{ $friday['whatsapp'] }}</textarea>
    </div>
</section>
