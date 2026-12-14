<section class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-emerald-100 bg-white p-4 shadow-sm">
    <div><h2 class="font-bold text-slate-900">Nomor Kupon Santunan</h2><p class="text-xs text-slate-500">Pengaturan dan export kupon final seluruh penerima pada tahun terpilih.</p></div>
    <button id="openCouponSettings" type="button" class="rounded-xl bg-emerald-700 px-4 py-2 font-semibold text-white">Pengaturan Nomor Kupon</button>
</section>
<dialog id="couponDialog" aria-labelledby="couponTitle">
    <div class="coupon-shell">
        <header class="coupon-header"><div><h2 id="couponTitle" class="text-lg font-bold">Pengaturan Nomor Kupon</h2><p id="couponYear" class="text-sm text-slate-500"></p></div><button id="closeCoupons" type="button" aria-label="Tutup pengaturan kupon">✕</button></header>
        <div class="coupon-body">
            <p class="mb-3 text-xs text-slate-600">Yatim dan Dhuafa digabung. Hanya peserta Terverifikasi yang memenuhi ketentuan usia. Export menggunakan nomor final tersimpan untuk seluruh periode.</p>
            <div id="couponStatus" role="status" class="mb-3 rounded-lg bg-slate-100 p-3 text-sm"></div>
            <div id="couponError" role="alert" class="mb-3 hidden rounded-lg bg-red-50 p-3 text-sm text-red-700"></div>
            <div class="mb-3 flex flex-wrap items-end gap-3">
                <label class="coupon-draft-only text-sm">Mode<select id="couponMode" class="mt-1 block rounded-lg border border-slate-300 p-2"><option value="automatic">Otomatis</option><option value="manual">Manual per sumber</option></select></label>
                <label class="coupon-draft-only text-sm">Nomor awal<input id="couponStart" type="number" min="1" max="1000000000" value="1" class="mt-1 block w-36 rounded-lg border border-slate-300 p-2"></label>
                <button id="reloadCoupons" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Muat ulang</button>
            </div>
            <p id="couponAdjustmentNote" class="mb-3 hidden rounded-lg bg-amber-50 p-3 text-xs text-amber-900">Penyesuaian mempertahankan nomor kupon dan snapshot lama. Opsi grouping RT/RW, warna, dan urutan sumber harus disimpan melalui penyesuaian ini agar diterapkan pada export. Peserta baru ditambahkan setelah nomor terakhir. Jika nomor final lama belum mengikuti urutan RT/nama, diperlukan reset dan finalisasi ulang untuk menyelaraskan nomornya; tidak ada renumber otomatis.</p>
            <div id="couponSources" class="space-y-2"></div>
            <p id="couponTotals" class="mt-3 text-sm font-bold"></p>
            <p id="couponPreviewStatus" class="mt-2 text-xs text-slate-500">Preview diperlukan untuk menyimpan nomor. Export kupon final dapat langsung digunakan.</p>
        </div>
        <footer class="coupon-footer">
            <div class="coupon-reset-actions">
            <button id="couponReset" type="button" hidden class="coupon-danger">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 6h18M9 6V4h6v2M5 6l1 14h12l1-14M10 10v6m4-6v6"/></svg>
                <span>Reset Kupon</span>
            </button>
            </div>
            <div class="coupon-footer-actions">
            <button id="couponAdjust" type="button" hidden class="coupon-secondary">Penyesuaian</button>
            <button id="couponPreview" type="button" class="rounded-lg border border-emerald-600 px-3 py-2 text-sm font-semibold text-emerald-800">Preview</button>
            <button id="couponDraft" type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Simpan draft</button>
            <button id="couponFinalize" type="button" class="coupon-primary">Finalisasi</button>
            <button id="couponExport" type="button" hidden class="coupon-primary">Export Daftar Nomor Kupon</button>
            </div>
        </footer>
    </div>
</dialog>
<style>
    #couponDialog { width:min(960px,calc(100% - 24px)); height:min(860px,calc(100dvh - 24px)); max-height:calc(100dvh - 24px); padding:0; border:0; border-radius:16px; color:#0f172a; overflow:hidden; }
    #couponDialog::backdrop { background:rgb(15 23 42 / .5); }
    .coupon-shell { display:flex; flex-direction:column; height:100%; min-height:0; }
    .coupon-header,.coupon-footer { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px; padding:16px; flex-shrink:0; background:white; }
    .coupon-header { border-bottom:1px solid #e2e8f0; } .coupon-footer { display:grid; grid-template-columns:auto minmax(0,1fr); border-top:1px solid #e2e8f0; box-shadow:0 -4px 16px rgb(15 23 42 / .04); position:relative; z-index:1; }
    .coupon-footer-actions { grid-column:2; display:flex; flex-wrap:wrap; justify-content:flex-end; align-items:center; gap:8px; min-width:0; }
    .coupon-reset-actions { grid-column:1; min-width:0; }
    .coupon-body { padding:20px; overflow:auto; flex:1 1 auto; min-height:0; }
    .coupon-source { display:grid; grid-template-columns:70px minmax(150px,1fr) 90px 110px minmax(140px,1fr); gap:12px; align-items:center; border:1px solid #e2e8f0; border-radius:12px; padding:14px; font-size:13px; }
    #couponDialog[data-finalized="false"][data-mode="automatic"] .coupon-source { grid-template-columns:70px minmax(150px,1fr) 90px minmax(140px,1fr); }
    #couponDialog[data-finalized="true"]:not([data-adjusting="true"]) .coupon-source { grid-template-columns:minmax(150px,1fr) 100px minmax(150px,1fr); }
    #couponDialog[data-finalized="true"][data-adjusting="true"] .coupon-source { grid-template-columns:70px minmax(150px,1fr) 90px minmax(140px,1fr); }
    .coupon-source input[type=number] { width:100%; border:1px solid #cbd5e1; border-radius:6px; padding:6px; }
    .coupon-color { display:flex; flex-direction:column; gap:4px; font-size:11px; color:#64748b; }
    .coupon-color input { width:52px; height:36px; padding:3px; background:white; border:1px solid #cbd5e1; border-radius:8px; cursor:pointer; }
    .coupon-swatch { display:inline-block; width:28px; height:28px; border:1px solid #cbd5e1; border-radius:7px; }
    .coupon-range { display:block; font-size:15px; color:#065f46; overflow-wrap:anywhere; }
    .coupon-range-label,.coupon-addition { display:block; font-size:11px; color:#64748b; }
    #couponDialog .coupon-primary { background:#047857; color:white; border:1px solid #047857; border-radius:10px; padding:11px 16px; font-size:14px; font-weight:700; }
    #couponDialog .coupon-secondary { background:white; color:#475569; border:1px solid #cbd5e1; border-radius:10px; padding:10px 14px; font-size:13px; }
    #couponDialog .coupon-danger { display:inline-flex; align-items:center; gap:7px; justify-self:start; background:white; color:#be123c; border:1px solid #e11d48; border-radius:10px; padding:10px 14px; font-size:13px; }
    #couponDialog .coupon-danger:hover:not(:disabled) { background:#ffe4e6; border-color:#e11d48; }
    #couponDialog[data-finalized="true"] #couponFinalize { background:white; color:#475569; border-color:#cbd5e1; }
    #couponDialog [hidden], #couponDialog[data-finalized="true"] .coupon-draft-only,
    #couponDialog[data-finalized="true"]:not([data-adjusting="true"]) .coupon-edit-only { display:none !important; }
    #couponDialog:not([data-finalized="true"]) .coupon-read-only, #couponDialog[data-adjusting="true"] .coupon-read-only { display:none; }
    #couponDialog button:disabled { opacity:.45; cursor:not-allowed; }
    @media(max-width:640px) { .coupon-body { padding:12px; } .coupon-source { grid-template-columns:65px minmax(100px,1fr) 65px; gap:8px; padding:10px; } #couponDialog[data-finalized="true"]:not([data-adjusting="true"]) .coupon-source { grid-template-columns:minmax(120px,1fr) 65px; } .coupon-range-box { grid-column:1 / -1; } .coupon-footer { padding:12px; grid-template-columns:minmax(0,1fr); } .coupon-footer-actions { grid-column:1; } .coupon-footer-actions button { flex:1 1 40%; } #couponExport { flex-basis:100%; } }
    @media(max-width:640px) { #couponDialog[data-finalized="true"][data-adjusting="true"] .coupon-source { grid-template-columns:65px minmax(100px,1fr) 65px; } }
    @media(max-width:640px) { #couponDialog[data-finalized="false"][data-mode="automatic"] .coupon-source { grid-template-columns:65px minmax(100px,1fr) 65px; } }
</style>
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const byId = id => document.getElementById(id);
    const dialog = byId('couponDialog');
    let state = null, sources = [], year = null, previewState = null, busy = false, adjusting = false, numberingMode = null, resetState = null;
    const urls = { index: @json(route('santunan-ramadhan.coupons.index')), preview: @json(route('santunan-ramadhan.coupons.preview')), save: @json(route('santunan-ramadhan.coupons.save')), export: @json(route('santunan-ramadhan.coupons.export')), reset: @json(route('santunan-ramadhan.coupons.reset')), resetState: @json(route('santunan-ramadhan.coupons.reset-state')) };
    const error = message => { byId('couponError').textContent = message || ''; byId('couponError').classList.toggle('hidden', !message); };
    const configurationKey = data => JSON.stringify({tahun_program: Number(data.tahun_program), mode: data.mode, start: Number(data.start),
        sources: data.sources.map(source => ({name: source.name, color: source.color.toLowerCase(), is_rt: !!source.is_rt, start: Number(source.start)}))});
    const hasPreview = () => !!previewState && !!state && previewState.key === configurationKey(payload()) && previewState.context === state.preview_context;
    const invalidate = () => {
        if (hasPreview()) return;
        previewState = null;
        dialog.querySelectorAll('.coupon-addition').forEach(element => element.textContent = '');
        byId('couponPreviewStatus').textContent = 'Preview diperlukan sebelum menyimpan. Tombol finalisasi/penyesuaian akan menyiapkannya; export kupon final tetap tersedia.';
        controls();
    };
    function controls() {
        dialog.querySelectorAll('button,input,select').forEach(element => element.disabled = busy || !state);
        byId('closeCoupons').disabled = false; byId('reloadCoupons').disabled = busy;
        byId('couponReset').hidden = !resetState?.has_data;
        byId('couponReset').disabled = busy || !resetState?.has_data;
        if (!state) return;
        const finalized = !!state.finalized_at;
        dialog.dataset.finalized = String(finalized); dialog.dataset.adjusting = String(adjusting);
        dialog.dataset.mode = byId('couponMode').value;
        dialog.querySelectorAll('.coupon-number').forEach(label => label.hidden = finalized || byId('couponMode').value !== 'manual');
        byId('couponDraft').hidden = finalized;
        byId('couponPreview').hidden = finalized && !adjusting;
        byId('couponFinalize').hidden = finalized && !adjusting;
        byId('couponAdjust').hidden = !finalized;
        byId('couponAdjust').textContent = adjusting ? 'Kembali ke kupon final' : 'Penyesuaian';
        byId('couponExport').hidden = !finalized;
        byId('couponPreviewStatus').hidden = finalized && !adjusting;
        byId('couponAdjustmentNote').classList.toggle('hidden', !finalized || !adjusting);
        byId('couponDraft').disabled = busy || !!state.finalized_at;
        byId('couponExport').disabled = busy || !state.can_export;
        byId('couponExport').title = state.can_export ? 'Download nomor final tersimpan; tidak memerlukan preview atau penyesuaian.' : 'Belum ada nomor kupon final yang masih valid.';
        byId('couponFinalize').textContent = state.finalized_at
            ? (hasPreview() ? 'Sesuaikan secara eksplisit' : 'Preview & sesuaikan')
            : (hasPreview() ? 'Finalisasi' : 'Preview & finalisasi');
        byId('couponMode').disabled = busy || !!state.finalized_at;
        byId('couponStart').disabled = busy || !!state.finalized_at;
        dialog.querySelectorAll('.coupon-start').forEach(input => input.disabled = busy || !!state.finalized_at || byId('couponMode').value !== 'manual');
    }
    function payload() {
        return { tahun_program: year, mode: byId('couponMode').value, start: Number(byId('couponStart').value),
            sources: sources.map(source => ({ name: source.name, color: source.color, is_rt: source.is_rt, start: Number(source.start) })) };
    }
    async function request(url, data, method = 'POST') {
        const response = await fetch(method === 'GET' ? url + '?' + new URLSearchParams(data) : url, {
            method, cache: 'no-store', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) },
            ...(method !== 'GET' ? {body: JSON.stringify(data)} : {})
        });
        const result = await response.json();
        if (!response.ok) {
            const failure = new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Permintaan gagal.');
            failure.status = response.status;
            failure.fields = result.errors || {};
            throw failure;
        }
        return result;
    }
    function localPreview() {
        if (!state) return;
        let next = state.finalized_at ? state.last + 1 : Number(byId('couponStart').value);
        let valid = !!state.finalized_at || (Number.isSafeInteger(next) && next > 0 && next <= 1000000000);
        sources.forEach((source, index) => {
            const count = Number(source.count);
            const start = !state.finalized_at && byId('couponMode').value === 'manual' ? Number(source.start) : next;
            if (!state.finalized_at && count && (!Number.isSafeInteger(start) || start < 1 || start > 1000000000 || start !== next)) valid = false;
            const range = byId('couponSources').children[index].querySelector('.coupon-range');
            range.textContent = state.finalized_at ? `Terbit: ${source.issued_range}` : (count ? `${start}–${start + count - 1}` : '—');
            if (hasPreview() && !state.finalized_at) {
                const preview = previewState.result.sources[index];
                range.textContent = `${state.finalized_at ? 'Tambahan: ' : ''}${preview.count ? preview.start+'–'+preview.end : '—'}`;
            }
            if (!state.finalized_at && count) next = start + count;
        });
        byId('couponTotals').textContent = state.finalized_at
            ? `Kupon final: ${state.issued} · Valid untuk export: ${state.issued - state.invalid} · Tidak valid: ${state.invalid} · Tambahan peserta belum berkupon: ${state.pending} · Nomor terakhir: ${state.last}`
            : `Penerima memenuhi syarat: ${state.total} · Nomor terakhir preview: ${next - 1}`;
        error(valid ? '' : 'Nomor harus positif dan berkesinambungan sesuai urutan sumber, tanpa overlap atau celah.');
        controls();
    }
    function renderSources() {
        const container = byId('couponSources'); container.replaceChildren();
        sources.forEach((source, index) => {
            const card = document.createElement('div'); card.className = 'coupon-source';
            const order = document.createElement('div'); order.className = 'coupon-edit-only';
            [-1, 1].forEach(direction => {
                const button = document.createElement('button'); button.type = 'button'; button.textContent = direction < 0 ? '↑' : '↓';
                button.className = 'rounded border px-2 py-1'; button.setAttribute('aria-label', `${direction < 0 ? 'Naikkan' : 'Turunkan'} ${source.name}`);
                button.onclick = () => { const target = index + direction; if (target < 0 || target >= sources.length) return; [sources[index], sources[target]] = [sources[target], sources[index]]; invalidate(); renderSources(); };
                order.append(button);
            });
            const label = document.createElement('div'); const title = document.createElement('strong'); title.textContent = source.name;
            const count = document.createElement('div'); count.className = 'coupon-source-count mt-1 text-xs text-slate-500';
            count.textContent = state.finalized_at ? `${source.issued_count} kupon final · ${source.active_count} valid · +${source.pending_count} peserta baru` : `${source.count} penerima`;
            const checkLabel = document.createElement('label'); checkLabel.className = 'coupon-edit-only text-xs';
            const check = document.createElement('input'); check.type = 'checkbox'; check.checked = source.is_rt;
            const groupingHint = document.createElement('div'); groupingHint.className = 'coupon-grouping-hint mt-1 text-xs text-slate-500';
            check.onchange = () => { source.is_rt = check.checked; invalidate(); groupingHint.textContent = groupingDescription(source); };
            checkLabel.append(check, ' Kelompokkan RT/RW');
            groupingHint.textContent = groupingDescription(source);
            label.append(title, count, checkLabel, groupingHint);
            const colorLabel = document.createElement('label'); colorLabel.className = 'coupon-color';
            const colorTitle = document.createElement('span'); colorTitle.textContent = 'Warna sumber';
            const swatch = document.createElement('span'); swatch.className = 'coupon-swatch coupon-read-only'; swatch.style.backgroundColor = source.color;
            const color = document.createElement('input'); color.type = 'color'; color.value = source.color; color.className = 'coupon-edit-only'; color.setAttribute('aria-label', 'Warna '+source.name);
            const hex = document.createElement('span'); hex.textContent = source.color.toUpperCase();
            color.oninput = () => { source.color = color.value; swatch.style.backgroundColor = color.value; hex.textContent = color.value.toUpperCase(); invalidate(); };
            colorLabel.append(colorTitle, color, swatch, hex);
            const numberLabel = document.createElement('label'); numberLabel.className = 'coupon-number coupon-draft-only text-xs'; numberLabel.append('Nomor awal');
            const start = document.createElement('input'); start.type = 'number'; start.min = '1'; start.max = '1000000000'; start.value = source.start; start.className = 'coupon-start';
            start.setAttribute('aria-label', 'Nomor awal '+source.name); start.oninput = () => { source.start = Number(start.value); invalidate(); localPreview(); }; numberLabel.append(start);
            const range = document.createElement('strong'); range.className = 'coupon-range';
            const rangeBox = document.createElement('div'); rangeBox.className = 'coupon-range-box';
            const rangeLabel = document.createElement('span'); rangeLabel.className = 'coupon-range-label'; rangeLabel.textContent = state.finalized_at ? 'Rentang tersimpan' : 'Rentang preview';
            const addition = document.createElement('span'); addition.className = 'coupon-addition coupon-edit-only';
            rangeBox.append(rangeLabel, range, addition);
            card.append(order, label, colorLabel, numberLabel, rangeBox); container.append(card);
        });
        localPreview();
    }
    function groupingDescription(source) {
        let message = `Grouping RT/RW: ${source.is_rt ? 'aktif' : 'nonaktif'} · ${source.region_count || 0} kelompok teridentifikasi · ${source.unresolved_region_count || 0} tanpa RT/RW jelas.`;
        if (!source.is_rt && source.region_count > 0) message += state.finalized_at
            ? ' Aktifkan melalui Penyesuaian, lalu konfirmasi simpan agar export dikelompokkan.'
            : ' Centang Kelompokkan RT/RW sebelum menyimpan/finalisasi untuk memisahkan kelompok.';
        const saved = state.configuration.sources.find(item => item.name === source.name);
        if (state.finalized_at && (source.number_order_mismatch || source.snapshot_grouping_mismatch > 0 || (source.issued_count > 0 && saved?.is_rt !== source.is_rt))) {
            message += ' Urutan nomor atau snapshot final berbeda dari urutan grouping ini. Nomor lama tetap; reset dan finalisasi ulang diperlukan agar nomor mengikuti urutan grup baru.';
        }
        return message;
    }
    function apply(result) {
        state = result; sources = result.configuration.sources.map(source => ({...source}));
        resetState = {
            has_data: !!result.has_saved_configuration || !!result.finalized_at || Number(result.issued) > 0,
            reset_token: result.reset_token,
        };
        numberingMode = result.configuration.mode;
        byId('couponMode').value = result.configuration.mode; byId('couponStart').value = result.configuration.start;
        byId('couponStatus').textContent = result.finalized_at
            ? `Finalisasi: ${result.finalized_at}. ${result.changed ? 'Data peserta berubah sejak finalisasi. ' : ''}${result.pending} penerima belum memiliki kupon; ${result.invalid} kupon tidak valid dan dikeluarkan dari export aktif.`
            : 'Draft / belum difinalisasi. Rentang yang tampil adalah preview dan belum menerbitkan kupon.';
        byId('couponAdjustmentNote').classList.toggle('hidden', !result.finalized_at);
        invalidate(); renderSources();
    }
    async function run(action) { if (busy) return; busy = true; error(''); controls(); try { await action(); } catch(e) { error(e.message); } finally { busy = false; controls(); } }
    async function load() {
        if (busy) return;
        adjusting = false;
        resetState = null;
        state = null; byId('couponSources').replaceChildren(); byId('couponTotals').textContent = ''; byId('couponStatus').textContent = 'Memuat pengaturan…';
        await run(async () => {
            try { resetState = await request(urls.resetState, {tahun_program: year}, 'GET'); }
            catch (failure) {
                resetState = null;
                error('Status reset belum dapat dimuat. Klik Muat ulang untuk mencoba kembali.');
            }
            controls();
            apply(await request(urls.index, {tahun_program: year}, 'GET'));
        });
    }
    byId('openCouponSettings').onclick = () => { if (busy) return; year = Number(byId('filterTahun').value); byId('couponYear').textContent = 'Tahun program '+year; dialog.showModal(); load(); };
    byId('closeCoupons').onclick = () => dialog.close();
    byId('reloadCoupons').onclick = load;
    byId('couponAdjust').onclick = () => {
        if (busy || !state) return;
        adjusting = !adjusting;
        if (!adjusting) { sources = state.configuration.sources.map(source => ({...source})); invalidate(); renderSources(); }
        controls();
    };
    byId('filterTahun').addEventListener('change', () => dialog.close());
    byId('couponMode').addEventListener('change', () => {
        const mode = byId('couponMode').value;
        // Start manual entry from the ranges currently calculated in automatic mode.
        // Loading a saved manual configuration keeps its explicitly entered values.
        if (!state.finalized_at && numberingMode === 'automatic' && mode === 'manual') {
            let next = Number(byId('couponStart').value);
            sources.forEach(source => { source.start = next; next += Number(source.count); });
        }
        numberingMode = mode;
        invalidate(); renderSources();
    });
    byId('couponStart').addEventListener('input', () => { invalidate(); localPreview(); });
    async function preparePreview(data) {
        const preview = await request(urls.preview, data);
        if (typeof preview.token !== 'string' || !preview.token || !preview.preview_context) throw new Error('Respons preview tidak lengkap. Silakan coba kembali.');
        state.preview_context = preview.preview_context;
        previewState = {token: preview.token, key: configurationKey(data), context: preview.preview_context, result: preview};
        sources.forEach((source, index) => {
            const row = preview.sources[index]; const card = byId('couponSources').children[index];
            if (state.finalized_at) card.querySelector('.coupon-addition').textContent = `Preview tambahan: ${row.count ? row.start+'–'+row.end : 'tidak ada'}`;
            else {
                source.count = row.count;
                source.region_count = row.region_count;
                source.unresolved_region_count = row.unresolved_region_count;
                card.querySelector('.coupon-source-count').textContent = `${row.count} penerima`;
                card.querySelector('.coupon-grouping-hint').textContent = groupingDescription(source);
                card.querySelector('.coupon-range').textContent = row.count ? row.start+'–'+row.end : '—';
            }
            if (row.is_rt && row.groups?.length) {
                const ranges = row.groups.map(group => `${group.region || 'RT/RW belum jelas'}: ${group.start}–${group.end} (${group.count} anak)`).join(' · ');
                card.querySelector('.coupon-addition').textContent = `${state.finalized_at ? 'Preview tambahan per RT' : 'Preview nomor per RT'}: ${ranges}`;
            }
        });
        if (!state.finalized_at) { state.total = preview.total; localPreview(); }
        byId('couponPreviewStatus').textContent = `Preview dikonfirmasi: ${preview.total} ${preview.append_only ? 'kupon tambahan' : 'kupon'}; nomor terakhir ${preview.last}. Belum diterbitkan.`;
        controls();
    }
    byId('couponPreview').onclick = () => run(() => preparePreview(payload()));
    const save = finalize => run(async () => {
        const data = payload();
        if (finalize && !hasPreview()) await preparePreview(data);
        // Freeze the exact configuration and token together through confirmation and submission.
        const saveData = {...data, revision: state.revision, finalize, adjust: !!state.finalized_at, token: finalize ? previewState.token : null};
        const groupedSources = data.sources.filter(source => source.is_rt).map(source => source.name).join(', ') || 'tidak ada';
        const summary = (finalize ? `${previewState.result.total} ${state.finalized_at ? 'kupon tambahan' : 'kupon'}; nomor terakhir ${previewState.result.last}. ` : '') + `Grouping RT/RW aktif: ${groupedSources}. `;
        const confirmed = await Swal.fire({ title: finalize ? (state.finalized_at ? 'Konfirmasi penyesuaian kupon?' : 'Finalisasi nomor kupon?') : 'Simpan draft?',
            text: summary + (state.finalized_at ? 'Nomor terbit dipertahankan. Peserta baru mendapat nomor setelah nomor terakhir; grouping RT/RW, warna dan urutan sumber disimpan sesuai pengaturan ini.' : 'Pastikan tahun, urutan sumber, pengelompokan RT/RW, dan rentang nomor sudah benar.'),
            icon: 'question', showCancelButton: true, confirmButtonText: 'Ya, simpan', cancelButtonText: 'Batal', target: dialog, heightAuto: false, returnFocus: false });
        if (!confirmed.isConfirmed) return;
        try {
            const result = await request(urls.save, saveData);
            adjusting = false;
            apply(result);
            byId('couponPreviewStatus').textContent = finalize ? 'Pengaturan berhasil difinalisasi. Export kupon final dapat langsung digunakan.' : 'Draft berhasil disimpan.';
        } catch (failure) {
            if (failure.fields?.token || failure.fields?.revision) {
                previewState = null;
                byId('couponPreviewStatus').textContent = failure.fields.revision ? 'Muat ulang pengaturan karena diubah oleh proses lain.' : 'Data berubah sejak preview. Preview ulang untuk meninjau perubahan.';
            }
            throw failure;
        }
    });
    byId('couponDraft').onclick = () => save(false);
    byId('couponFinalize').onclick = () => save(true);
    if (byId('couponReset')) byId('couponReset').onclick = () => run(async () => {
        const resetYear = year;
        const phrase = `RESET ${resetYear}`;
        const resetToken = resetState.reset_token;
        const confirmed = await Swal.fire({
            title: `Reset nomor kupon tahun ${resetYear}?`,
            text: `Seluruh draft, konfigurasi, dan nomor kupon tahun ${resetYear} akan dihapus. Data peserta, verifikasi, RT/RW, sumber informasi, dan tahun lainnya tetap dipertahankan. Ketik ${phrase} untuk melanjutkan.`,
            icon: 'warning', input: 'text', inputLabel: `Ketik ${phrase}`, inputPlaceholder: phrase,
            inputAttributes: { autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' },
            inputValidator: value => value === phrase ? undefined : `Konfirmasi harus tepat: ${phrase}`,
            showCancelButton: true, confirmButtonText: 'Reset nomor kupon', cancelButtonText: 'Batal',
            confirmButtonColor: '#be123c', target: dialog, heightAuto: false, returnFocus: false,
        });
        if (!confirmed.isConfirmed) return;
        try {
            const result = await request(urls.reset, {tahun_program: resetYear, confirmation: confirmed.value, reset_token: resetToken});
            previewState = null;
            adjusting = false;
            apply(result.state);
            byId('couponPreviewStatus').textContent = 'Reset berhasil. Mulai pengaturan baru dari nomor 1; preview lama sudah dibatalkan.';
            await Swal.fire({icon: 'success', title: 'Reset berhasil', text: result.message, target: dialog, heightAuto: false, returnFocus: false});
        } catch (failure) {
            await Swal.fire({icon: 'error', title: 'Reset gagal', text: failure.message, target: dialog, heightAuto: false, returnFocus: false});
            throw failure;
        }
    });
    byId('couponExport').onclick = () => run(async () => {
        const response = await fetch(urls.export, {method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':@json(csrf_token())}, body: JSON.stringify({tahun_program:year})});
        const contentType = response.headers.get('Content-Type') || '';
        if (response.redirected) throw new Error('Export dialihkan oleh server. Periksa sesi lalu coba kembali.');
        if (!response.ok || !contentType.includes('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')) {
            const result = contentType.includes('application/json') ? await response.json() : null;
            throw new Error(Object.values(result?.errors || {}).flat().join(' ') || result?.message || 'Download kupon gagal. Silakan coba kembali.');
        }
        const url = URL.createObjectURL(await response.blob()); const link = document.createElement('a'); link.href = url; link.download = `Daftar-Nomor-Kupon-Santunan-${year}.xlsx`; document.body.appendChild(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(url), 1000);
    });
});
</script>
@endpush
