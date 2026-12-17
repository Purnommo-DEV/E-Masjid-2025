@extends('masjid.master-guest')
@section('title', 'Data Usulan Peserta Santunan')
@section('content')
<main id="proposalPage" class="proposal-page">
    <header class="p-heading"><div><a href="{{ route('santunan-ramadhan.index') }}">← Santunan Ramadhan</a><h1>Data Usulan Peserta Santunan</h1><p>Penampungan usulan sebelum disetujui ke data utama. Program aktif: <strong>{{ $activeYear }}</strong>.</p></div><button id="proposalAdd" class="pbtn primary" type="button">+ Tambah Usulan</button></header>
    @unless($ready)<p class="p-message warning">Migration santunan_proposals belum dijalankan. Jalankan migration yang disiapkan sebelum menggunakan fitur ini.</p>@endunless
    <div id="proposalError" class="p-message danger" role="alert" hidden></div>
    <section class="p-summary" aria-label="Ringkasan usulan">
        @foreach(['total'=>'Total Usulan','pending'=>'Menunggu Persetujuan','approved'=>'Disetujui','rejected'=>'Ditolak'] as $key=>$label)
            <div class="p-stat {{ $key }}"><span>{{ $label }}</span><strong id="summary-{{ $key }}">—</strong></div>
        @endforeach
    </section>
    <section class="p-panel">
        <form id="proposalFilters" class="p-filters">
            <label>Tahun<select name="tahun">@foreach($yearOptions as $year)<option value="{{ $year }}" @selected((int)$year === $activeYear)>{{ $year }}</option>@endforeach</select></label>
            <label>Kategori<select name="kategori"><option value="">Semua</option><option value="yatim_dhuafa">Yatim yang Dhuafa</option><option value="dhuafa">Dhuafa</option></select></label>
            <label>Sumber Informasi<select name="sumber_informasi" id="proposalSourceFilter"><option value="">Semua</option></select></label>
            <label>RT<input name="rt" maxlength="5" placeholder="Semua"></label>
            <label>RW<input name="rw" maxlength="5" placeholder="Semua"></label>
            <label>Status Usia<select name="status_usia"><option value="">Semua</option><option value="memenuhi_batas_umur">Memenuhi batas</option><option value="melebihi_batas_umur">Melebihi batas</option><option value="perlu_verifikasi">Perlu verifikasi usia</option></select></label>
            <label>Status Usulan<select name="status"><option value="">Semua</option><option value="pending">Menunggu Persetujuan</option><option value="approved">Disetujui</option><option value="rejected">Ditolak</option></select></label>
            <label class="p-search">Pencarian<input name="search" maxlength="150" placeholder="Nama anak, orang tua, atau pengusul"></label>
            <label>Urutkan<select id="proposalSort"><option value="created_at:desc">Terbaru</option><option value="nama_lengkap:asc">Nama A–Z</option><option value="nama_lengkap:desc">Nama Z–A</option><option value="status:asc">Status</option><option value="sumber_informasi:asc">Sumber A–Z</option></select></label>
            <label>Per halaman<select id="proposalPageSize"><option>10</option><option selected>20</option><option>50</option><option>100</option></select></label>
        </form>
        <p class="p-muted">Ringkasan mengikuti filter di atas, kecuali status usulan. Hanya usulan Menunggu yang dapat diedit atau dihapus.</p>
        <div class="p-toolbar"><div><strong id="proposalSelected">0 dipilih</strong><button id="proposalBulkApprove" class="pbtn" type="button">Setujui Pilihan</button><button id="proposalBulkReject" class="pbtn red" type="button">Tolak Pilihan</button></div><button id="proposalExport" class="pbtn" type="button">Export Data Usulan</button></div>
        <p id="proposalLoading" class="p-muted" role="status" hidden>Memproses…</p>
        <div class="p-table-wrap"><table class="p-table"><thead><tr><th><input id="proposalSelectAll" type="checkbox" aria-label="Pilih semua usulan pending halaman ini"></th><th>No</th><th>Nama Anak</th><th>Kategori</th><th>Sumber / RT/RW</th><th>Umur / Status Usia</th><th>Pengusul</th><th>Status Usulan</th><th>Aksi</th></tr></thead><tbody id="proposalRows"><tr><td colspan="9">Memuat data…</td></tr></tbody></table></div>
        <footer class="p-pagination"><span id="proposalPagination" aria-live="polite"></span><div><button id="proposalPrevious" type="button" class="pbtn">Sebelumnya</button><button id="proposalNext" type="button" class="pbtn">Berikutnya</button></div></footer>
    </section>
    <datalist id="proposalSourceOptions"></datalist>
    <dialog id="proposalEditor" class="p-dialog" aria-labelledby="proposalFormTitle"><form id="proposalForm" class="p-dialog-shell">
        <header><h2 id="proposalFormTitle">Tambah Usulan</h2><button type="button" data-close="proposalEditor" class="pbtn" aria-label="Tutup form">✕</button></header>
        <div class="p-dialog-body"><p id="proposalAgeNotice" class="p-message warning" role="status">Usia di atas batas santunan tetap dapat diusulkan.</p><div id="proposalFormFields" class="p-form-grid"></div></div>
        <footer><button type="button" data-close="proposalEditor" class="pbtn">Batal</button><button type="submit" class="pbtn primary">Simpan Usulan</button></footer>
    </form></dialog>
    <dialog id="proposalDetail" class="p-dialog" aria-labelledby="proposalDetailTitle"><div class="p-dialog-shell"><header><h2 id="proposalDetailTitle">Detail Usulan</h2><button type="button" data-close="proposalDetail" class="pbtn" aria-label="Tutup detail">✕</button></header><div id="proposalDetailContent" class="p-dialog-body"></div><footer><button type="button" data-close="proposalDetail" class="pbtn">Tutup</button></footer></div></dialog>
</main>
<style>
.proposal-page{max-width:1500px;margin:auto;padding:28px 20px;color:#0f172a}.p-heading,.p-toolbar,.p-pagination{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}.p-heading{margin-bottom:22px}.p-heading a{color:#047857;font-size:13px}.p-heading h1{font-size:28px;font-weight:800;margin:8px 0}.p-heading p,.p-muted{font-size:12px;color:#64748b;line-height:1.6}.pbtn{display:inline-flex;align-items:center;justify-content:center;border:1px solid #cbd5e1;border-radius:9px;padding:9px 13px;background:white;color:#334155;font-size:13px;font-weight:600;cursor:pointer;white-space:nowrap}.pbtn:hover{background:#f1f5f9}.pbtn.primary{background:#047857;color:white;border-color:#047857}.pbtn.red{border-color:#fda4af;color:#be123c}.pbtn:disabled{opacity:.45;cursor:not-allowed}.p-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:20px}.p-stat{padding:18px;border:1px solid #e2e8f0;background:white;border-radius:14px}.p-stat strong{display:block;font-size:28px;margin-top:6px}.p-stat span{font-size:13px;font-weight:600}.p-stat.pending{background:#fffbeb}.p-stat.approved{background:#ecfdf5}.p-stat.rejected{background:#fff1f2}.p-panel{border:1px solid #e2e8f0;border-radius:16px;background:white;padding:20px;box-shadow:0 4px 20px rgb(15 23 42 / .04)}.p-filters{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px}.proposal-page label{display:flex;flex-direction:column;gap:5px;font-size:12px;font-weight:600}.proposal-page input:not([type=checkbox]),.proposal-page select,.proposal-page textarea{border:1px solid #cbd5e1;border-radius:8px;min-width:0;width:100%;padding:9px 10px;font-size:13px;background:white;color:#0f172a}.proposal-page input:focus,.proposal-page select:focus,.proposal-page textarea:focus{outline:2px solid #6ee7b7;outline-offset:1px}.proposal-page input[readonly]{background:#f8fafc}.p-search{grid-column:span 2}.p-toolbar{padding:16px 0}.p-toolbar>div{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.p-toolbar strong{font-size:12px;margin-right:8px}.p-table-wrap{overflow:auto}.p-table{width:100%;min-width:1080px;border-collapse:collapse;font-size:12px}.p-table th{text-align:left;background:#f8fafc;color:#475569;white-space:nowrap}.p-table th,.p-table td{padding:12px 10px;border-bottom:1px solid #e2e8f0;vertical-align:top}.p-table td .pbtn{padding:6px 8px;font-size:11px;margin:2px}.p-badge{display:inline-block;padding:5px 8px;border-radius:8px;font-size:11px;font-weight:700}.p-badge.pending{background:#fef3c7;color:#92400e}.p-badge.approved{background:#d1fae5;color:#065f46}.p-badge.rejected{background:#fee2e2;color:#991b1b}.p-pagination{padding-top:16px;font-size:12px}.p-pagination>div{display:flex;gap:8px}.p-message{padding:12px 14px;border-radius:9px;font-size:13px;line-height:1.6;margin-bottom:14px}.p-message.warning{background:#fffbeb;color:#92400e}.p-message.danger{background:#fff1f2;color:#9f1239}.p-message.success{background:#ecfdf5;color:#065f46}.p-dialog{width:min(820px,calc(100% - 24px));height:min(800px,calc(100dvh - 24px));max-height:calc(100dvh - 24px);padding:0;border:0;border-radius:14px;overflow:hidden}.p-dialog::backdrop{background:rgb(15 23 42 / .5)}.p-dialog-shell{height:100%;display:flex;flex-direction:column;min-height:0}.p-dialog header,.p-dialog footer{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:16px 20px;flex-shrink:0;border-bottom:1px solid #e2e8f0}.p-dialog footer{justify-content:flex-end;border-bottom:0;border-top:1px solid #e2e8f0}.p-dialog h2{font-size:18px;font-weight:700}.p-dialog-body{padding:20px;overflow:auto;min-height:0;flex:1}.p-form-grid,.p-detail-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.p-form-grid .wide,.p-detail-grid .wide{grid-column:1/-1}.p-detail-grid dt{color:#64748b;font-size:12px}.p-detail-grid dd{margin:4px 0 0;font-size:14px;white-space:pre-wrap;overflow-wrap:anywhere}.proposal-page [hidden]{display:none!important}.proposal-page input[type=checkbox]{accent-color:#059669;width:16px;height:16px}.p-review-item{padding:12px 0;border-bottom:1px solid #e2e8f0;text-align:left;font-size:13px}.p-review-item select{width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:8px;margin-top:8px}
@media(max-width:760px){.proposal-page{padding:20px 12px}.p-heading h1{font-size:23px}.p-summary{grid-template-columns:1fr 1fr;gap:8px}.p-stat{padding:13px}.p-panel{padding:12px}.p-filters{grid-template-columns:1fr 1fr}.p-form-grid,.p-detail-grid{grid-template-columns:1fr}.p-search{grid-column:1/-1}.p-toolbar>.pbtn{width:100%}.p-dialog-body{padding:14px}}
</style>
@endsection
@include('masjid.mrj.guest.pendaftaran.age-helper')
@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('proposalPage'), el = id => document.getElementById(id);
    const urls = {data:@json(route('santunan-ramadhan.proposals.data')),store:@json(route('santunan-ramadhan.proposals.store')),review:@json(route('santunan-ramadhan.proposals.review')),decision:@json(route('santunan-ramadhan.proposals.decision')),export:@json(route('santunan-ramadhan.proposals.export'))};
    const activeYear = @json($activeYear), activeBounds = @json($ageBounds), ready = @json($ready);
    const sourceOptions = @json($sourceOptions);
    const labels = {pending:'Menunggu Persetujuan',approved:'Disetujui',rejected:'Ditolak'};
    let busy = false, page = 1, lastPage = 1, rows = [], original = null, formBounds = activeBounds, timer;
    const selected = new Map();
    const fields = [
        ['tahun_program','Tahun Program','number',true],['nama_pengusul','Nama Pengusul','text',true,150],
        ['nama_lengkap','Nama Lengkap Anak','text',true,150],['nama_panggilan','Nama Panggilan','text',false,60],
        ['kategori','Kategori','select',true,[['yatim_dhuafa','Yatim yang Dhuafa'],['dhuafa','Dhuafa']]],
        ['jenis_kelamin','Jenis Kelamin','select',true,[['L','Laki-laki'],['P','Perempuan']]],
        ['tanggal_lahir','Tanggal Lahir','date',false],['umur','Umur pada Tanggal Acuan','number',false],
        ['umur_satuan','Satuan Umur','select',false,[['tahun','Tahun'],['bulan','Bulan'],['hari','Hari']]],
        ['nama_orang_tua','Nama Orang Tua / Wali','text',true,255],['pekerjaan_orang_tua','Pekerjaan Orang Tua / Wali','text',false,255],
        ['no_wa','WhatsApp (08…)','tel',false,30],['sumber_informasi','Sumber Informasi','text',true,255],
        ['rt','RT','text',false,5],['rw','RW','text',false,5],['nama_rt','Nama Ketua RT','text',false,150],
        ['alamat','Alamat Lengkap','textarea',true,255],['catatan_tambahan','Keterangan Tambahan Peserta','textarea',false,500],
        ['catatan_usulan','Catatan Usulan','textarea',false,2000],
    ];
    const input = name => el('proposalForm').elements.namedItem(name);
    const escape = value => { const node = document.createElement('span'); node.textContent = value ?? ''; return node.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); };
    const badge = status => `<span class="p-badge ${status}">${labels[status]}</span>`;
    function filters() { return Object.fromEntries([...el('proposalFilters').elements].filter(node=>node.name).map(node=>[node.name,node.value])); }
    function target() { return el('proposalEditor').open ? el('proposalEditor') : (el('proposalDetail').open ? el('proposalDetail') : document.body); }
    function notice(title, text, icon='success') { return Swal.fire({title,text,icon,target:target(),heightAuto:false,returnFocus:false}); }
    async function request(url, data={}, method='POST') {
        const response = await fetch(method==='GET' ? url+'?'+new URLSearchParams(data) : url, {method,cache:'no-store',headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':@json(csrf_token())},...(method==='GET' ? {} : {body:JSON.stringify(data)})});
        const type = response.headers.get('Content-Type') || '';
        if (!type.includes('application/json')) throw new Error('Respons server tidak dapat dibaca. Silakan coba kembali.');
        const result = await response.json();
        if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Permintaan gagal.');
        return result;
    }
    function controls() {
        root.querySelectorAll('button,input,select,textarea').forEach(node => node.disabled = busy || !ready);
        el('proposalBulkApprove').disabled = busy || !ready || !selected.size;
        el('proposalBulkReject').disabled = busy || !ready || !selected.size;
        el('proposalPrevious').disabled = busy || !ready || page<=1;
        el('proposalNext').disabled = busy || !ready || page>=lastPage;
        el('proposalLoading').hidden = !busy;
        el('proposalSelected').textContent = selected.size+' dipilih';
    }
    async function run(action) {
        if (busy || !ready) return;
        busy=true; el('proposalError').hidden=true; controls();
        try { await action(); } catch(error) { el('proposalError').textContent=error.message; el('proposalError').hidden=false; await notice('Tidak dapat diproses',error.message,'error'); }
        finally { busy=false; controls(); }
    }
    function buildForm() {
        fields.forEach(([name,label,type,required,extra]) => {
            const wrapper=document.createElement('label'); wrapper.textContent=label+(required?' *':'');
            const node=document.createElement(type==='select'?'select':(type==='textarea'?'textarea':'input'));
            node.name=name; node.required=required;
            if (type==='select') { node.add(new Option('Pilih…','')); extra.forEach(([value,text])=>node.add(new Option(text,value))); }
            else if (type!=='textarea') node.type=type;
            if (type==='number') { node.min='0'; node.step='1'; }
            if (typeof extra==='number') node.maxLength=extra;
            if (type==='textarea') { node.rows=3; wrapper.className='wide'; }
            if (name==='tahun_program') node.readOnly=true;
            if (name==='sumber_informasi') node.setAttribute('list','proposalSourceOptions');
            wrapper.append(node); el('proposalFormFields').append(wrapper);
        });
        ['tanggal_lahir','umur','umur_satuan'].forEach(name=>input(name).addEventListener('input',renderAge));
    }
    function renderAge() {
        const date=input('tanggal_lahir'), age=input('umur'), unit=input('umur_satuan');
        age.required=unit.required=!date.value; age.readOnly=!!date.value;
        const note=el('proposalAgeNotice'); note.className='p-message warning'; date.setCustomValidity('');
        if (!date.value) { note.textContent=`Usia manual perlu verifikasi tanggal lahir. Batas kelayakan santunan ${formBounds.limit_label}; peserta di atas batas tetap dapat diusulkan.`; return; }
        const result=window.SantunanAge.evaluate(date.value,formBounds);
        date.setCustomValidity(result.input_valid?'':result.error);
        if (result.years!==undefined) { age.value=result.years>0?result.years:(result.months>0?result.months:result.days); unit.value=result.years>0?'tahun':(result.months>0?'bulan':'hari'); }
        note.textContent=result.error || `Umur pada acuan ${formBounds.reference_date}: ${result.years} tahun ${result.months} bulan ${result.days} hari. Memenuhi batas usia.`;
        if (result.valid) note.className='p-message success';
    }
    function openForm(record=null) {
        original=record; formBounds=record?.age_bounds || activeBounds;
        el('proposalForm').reset(); fields.forEach(([name])=>input(name).value=record?.[name] ?? '');
        input('tahun_program').value=record?.tahun_program ?? activeYear;
        el('proposalFormTitle').textContent=record?'Edit Usulan':'Tambah Usulan'; renderAge(); el('proposalEditor').showModal();
    }
    async function load() {
        const [sort,direction]=el('proposalSort').value.split(':');
        const response=await request(urls.data,{...filters(),page,per_page:el('proposalPageSize').value,sort,direction},'GET');
        lastPage=Math.max(1,response.records.last_page);
        if (page>lastPage) {page=lastPage; return load();}
        rows=response.records.data; selected.clear(); el('proposalSelectAll').checked=false;
        ['total','pending','approved','rejected'].forEach(key=>el('summary-'+key).textContent=response.summary[key] ?? 0);
        const source=el('proposalSourceFilter').value;
        const names=[...new Set([...sourceOptions,...response.sources,...(source?[source]:[])])].sort((a,b)=>a.localeCompare(b));
        el('proposalSourceFilter').replaceChildren(new Option('Semua','')); el('proposalSourceOptions').replaceChildren();
        names.forEach(name=>{el('proposalSourceFilter').add(new Option(name,name)); const option=document.createElement('option'); option.value=name; el('proposalSourceOptions').append(option);});
        el('proposalSourceFilter').value=source;
        el('proposalRows').innerHTML=rows.map((row,index)=>`<tr><td>${row.status==='pending'?`<input type="checkbox" data-select="${row.id}" aria-label="Pilih ${escape(row.nama_lengkap)}">`:''}</td><td>${response.records.from+index}</td><td><strong>${escape(row.nama_lengkap)}</strong><div class="p-muted">${escape(row.tahun_program)} · ${row.jenis_kelamin==='L'?'Laki-laki':'Perempuan'}</div></td><td>${row.kategori==='dhuafa'?'Dhuafa':'Yatim yang Dhuafa'}</td><td>${escape(row.sumber_informasi)}<div class="p-muted">RT ${escape(row.rt || '-')} / RW ${escape(row.rw || '-')}</div></td><td>${escape(row.age.age || row.umur+' '+row.umur_satuan)}<div class="p-muted">${escape(row.age.label)}</div></td><td>${escape(row.nama_pengusul)}</td><td>${badge(row.status)}</td><td><button type="button" class="pbtn" data-action="detail" data-id="${row.id}">Detail</button>${row.status==='pending'?`<button type="button" class="pbtn" data-action="edit" data-id="${row.id}">Edit</button><button type="button" class="pbtn" data-action="approve" data-id="${row.id}">Setujui</button><button type="button" class="pbtn red" data-action="reject" data-id="${row.id}">Tolak</button><button type="button" class="pbtn red" data-action="delete" data-id="${row.id}">Hapus</button>`:''}</td></tr>`).join('') || '<tr><td colspan="9">Tidak ada usulan sesuai filter.</td></tr>';
        el('proposalPagination').textContent=`Halaman ${page} dari ${lastPage} · ${response.records.total} usulan`;
        controls();
    }
    function selection(list) { return {ids:list.map(row=>row.id),versions:Object.fromEntries(list.map(row=>[row.id,row.revision]))}; }
    async function decision(list,action) {
        const data=selection(list); let choices={}, reason=null;
        if (action==='approved') {
            const response=await request(urls.review,data);
            const html=response.review.map(row=>`<div class="p-review-item"><strong>${escape(row.nama)}</strong><p>${row.status==='new'?'Identitas baru; akan dibuat sebagai peserta belum terverifikasi.':(row.status==='matched'?`Gunakan identitas ${escape(row.existing_name)}. ${row.already_registered?'Participation tahun yang sama sudah ada; hanya ditautkan.':'Buat participation baru, belum terverifikasi.'}`:'Identitas perlu dikonfirmasi. Pilih kandidat existing yang benar; jangan lanjutkan bila belum yakin.')}</p>${row.status==='ambiguous'?`<select data-match="${row.id}" aria-label="Konfirmasi identitas ${escape(row.nama)}"><option value="">Pilih identitas yang telah dipastikan sama…</option>${row.candidates.map(c=>`<option value="${escape(c.person_id)}">${escape(c.nama)} · ${escape(c.tanggal_lahir || '-')} · ${escape(c.nama_orang_tua || '-')} · ${escape((c.evidence || []).join(', '))}</option>`).join('')}</select>`:''}</div>`).join('');
            const confirm=await Swal.fire({title:`Setujui ${list.length} usulan?`,html,icon:'question',showCancelButton:true,confirmButtonText:'Ya, setujui',cancelButtonText:'Batal',heightAuto:false,returnFocus:false,
                preConfirm:()=>{const selected={}; for(const node of Swal.getPopup().querySelectorAll('[data-match]')) {if(!node.value){Swal.showValidationMessage('Konfirmasi seluruh kandidat identitas terlebih dahulu.');return false;} selected[node.dataset.match]=node.value;} return selected;}});
            if(!confirm.isConfirmed)return; choices=confirm.value;
        } else {
            const confirm=await Swal.fire({title:`Tolak ${list.length} usulan?`,text:'Usulan tetap disimpan sebagai riwayat; tidak masuk ke peserta utama.',input:'textarea',inputLabel:'Alasan penolakan',inputAttributes:{maxlength:2000},inputValidator:value=>value.trim().length>=3?undefined:'Alasan penolakan minimal 3 karakter.',icon:'warning',showCancelButton:true,confirmButtonText:'Tolak usulan',cancelButtonText:'Batal',confirmButtonColor:'#be123c',heightAuto:false,returnFocus:false});
            if(!confirm.isConfirmed)return; reason=confirm.value.trim();
        }
        const result=await request(urls.decision,{...data,action,choices,reason}); await load(); await notice('Berhasil',result.message);
    }
    buildForm();
    el('proposalAdd').onclick=()=>openForm();
    root.querySelectorAll('[data-close]').forEach(button=>button.onclick=()=>el(button.dataset.close).close());
    ['proposalEditor','proposalDetail'].forEach(id=>el(id).addEventListener('cancel',event=>{if(busy)event.preventDefault();}));
    el('proposalForm').addEventListener('submit',event=>{
        event.preventDefault(); const data=Object.fromEntries(new FormData(event.currentTarget));
        data.umur=data.umur===''?null:Number(data.umur); data.source_id=original?.sumber_informasi===data.sumber_informasi?original.source_id:null;
        if(original)data.revision=original.revision;
        run(async()=>{const result=await request(original?urls.store+'/'+original.id:urls.store,data,original?'PUT':'POST'); el('proposalEditor').close(); await load(); await notice('Berhasil',result.message);});
    });
    el('proposalRows').addEventListener('change',event=>{const id=Number(event.target.dataset.select);if(!id)return;const row=rows.find(row=>row.id===id);event.target.checked?selected.set(id,row):selected.delete(id);controls();});
    el('proposalSelectAll').onchange=event=>{selected.clear(); root.querySelectorAll('[data-select]').forEach(node=>{node.checked=event.target.checked;if(node.checked){const row=rows.find(row=>row.id===Number(node.dataset.select));selected.set(row.id,row);}});controls();};
    el('proposalRows').addEventListener('click',event=>{
        const button=event.target.closest('[data-action]'); if(!button)return;
        const row=rows.find(row=>row.id===Number(button.dataset.id)); if(!row)return;
        run(async()=>{
            if(button.dataset.action==='approve'||button.dataset.action==='reject')return decision([row],button.dataset.action==='approve'?'approved':'rejected');
            if(button.dataset.action==='delete') {const confirm=await Swal.fire({title:'Hapus usulan pending?',text:row.nama_lengkap,icon:'warning',showCancelButton:true,confirmButtonText:'Hapus',cancelButtonText:'Batal',confirmButtonColor:'#be123c',heightAuto:false,returnFocus:false});if(!confirm.isConfirmed)return; const result=await request(urls.store+'/'+row.id,{revision:row.revision},'DELETE');await load();return notice('Berhasil',result.message);}
            const record=await request(urls.store+'/'+row.id,{},'GET');
            if(button.dataset.action==='edit')return openForm(record);
            const detailFields=[...fields.map(([name,label])=>[name,label]),['status','Status Usulan'],['alasan_penolakan','Alasan Penolakan'],['approved_at','Waktu Persetujuan'],['rejected_at','Waktu Penolakan'],['created_at','Dibuat'],['updated_at','Diperbarui'],['person_id','Referensi Person'],['participation_id','Referensi Participation']];
            el('proposalDetailContent').innerHTML=`<p class="p-message warning">${escape(record.age.label)} · Acuan ${escape(record.age_bounds.reference_date)}. Kelayakan usia tidak membatasi pendaftaran atau persetujuan usulan.</p><dl class="p-detail-grid">${detailFields.map(([name,label])=>`<div><dt>${escape(label)}</dt><dd>${escape(name==='status'?labels[record.status]:(name==='kategori'?(record.kategori==='dhuafa'?'Dhuafa':'Yatim yang Dhuafa'):(record[name] ?? '-')))}</dd></div>`).join('')}</dl>`; el('proposalDetail').showModal();
        });
    });
    el('proposalBulkApprove').onclick=()=>run(()=>decision([...selected.values()],'approved'));
    el('proposalBulkReject').onclick=()=>run(()=>decision([...selected.values()],'rejected'));
    el('proposalFilters').onsubmit=event=>event.preventDefault();
    el('proposalFilters').addEventListener('change',()=>{page=1;run(load);});
    el('proposalFilters').elements.namedItem('search').addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>{page=1;run(load);},350);});
    el('proposalPrevious').onclick=()=>{page--;run(load);}; el('proposalNext').onclick=()=>{page++;run(load);};
    el('proposalExport').onclick=()=>{const data=filters();run(async()=>{
        const response=await fetch(urls.export,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':@json(csrf_token())},body:JSON.stringify(data)});
        const type=response.headers.get('Content-Type') || '';
        if(!response.ok || !type.includes('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')){const result=type.includes('application/json')?await response.json():{};throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Export gagal.');}
        const url=URL.createObjectURL(await response.blob()),link=document.createElement('a');link.href=url;link.download=`Data-Usulan-Santunan-${data.tahun}.xlsx`;document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
    });};
    controls(); if(ready)run(load);else el('proposalRows').innerHTML='<tr><td colspan="9">Fitur tersedia setelah migration dijalankan.</td></tr>';
});
</script>
@endpush
