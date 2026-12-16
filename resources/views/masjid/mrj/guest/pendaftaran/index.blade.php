@extends('masjid.master-guest')
@push('head')

    {{-- BASIC SEO --}}
    <title>Pendaftaran Santunan Ramadhan {{ $selectedYear }} | Masjid Raudhotul Jannah</title>
    <meta name="description" content="Masjid Raudhotul Jannah membuka pendaftaran santunan Ramadhan untuk anak yatim dan dhuafa di lingkungan Taman Cipulir Estate. Silakan daftar atau bantu sebarkan.">

    {{-- OPEN GRAPH (WA & FB) --}}
    <meta property="og:type" content="article">
    <meta property="og:title" content="Pendaftaran Santunan Ramadhan 1447H – Masjid Raudhotul Jannah">
    <meta property="og:description" content="Form pendaftaran santunan anak yatim & dhuafa Ramadhan di Masjid Raudhotul Jannah.">
    <meta property="og:image" content="{{ secure_url('images/default-ramadhan.jpg') }}">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:site_name" content="Masjid Raudhotul Jannah">
    <meta property="og:locale" content="id_ID">

    {{-- FIX WA IMAGE --}}
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">

    {{-- TWITTER --}}
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="Pendaftaran Santunan Ramadhan 1447H – Masjid Raudhotul Jannah">
    <meta name="twitter:description" content="Form pendaftaran santunan anak yatim & dhuafa Ramadhan.">
    <meta name="twitter:image" content="{{ secure_url('images/default-ramadhan.jpg') }}">

@endpush
@section('content')
<section class="py-16 bg-gradient-to-br from-slate-50 to-white">
    <div class="container mx-auto px-4 lg:px-6">
        <div class="max-w-3xl mx-auto">
            <!-- Card Utama -->
            <div class="bg-white rounded-2xl border border-emerald-100/60 shadow-lg overflow-hidden">
                <div class="p-4 lg:p-8">
                    <!-- HEADER UTAMA -->
                    <div class="relative overflow-hidden mb-12">
                        <!-- Background lembut -->
                        <div class="absolute inset-0 bg-gradient-to-br from-emerald-50 via-white to-teal-50"></div>

                        <div class="relative max-w-9xl mx-auto px-4 sm:px-2 lg:px-4 py-10 text-center">

                            <!-- Logo Center -->
                            <div class="flex items-center justify-center gap-3 sm:gap-4 mb-6">
                                <img src="{{ asset('assets/mrj/mrj-mtrj.png') }}"
                                     alt="Logo MRJ"
                                     class="h-16 sm:h-20 md:h-28 drop-shadow-md">
                            </div>

                            <!-- Card Konten -->
                            <div class="max-w-4xl mx-auto bg-white/80 backdrop-blur-md rounded-3xl border border-emerald-100 shadow-xl p-6 sm:p-8 md:p-10">

                                <h1 class="text-2xl sm:text-3xl md:text-4xl font-extrabold text-emerald-800 leading-snug mb-5">
                                    Pendataan Santunan Anak Yatim & Anak Dhuafa
                                    <span class="block text-lg sm:text-xl md:text-2xl font-semibold text-emerald-600 mt-1">
                                        MRJ & MTRJ — Tahun Program {{ $selectedYear }}
                                    </span>
                                </h1>

                                <p class="text-base sm:text-lg text-slate-700 leading-relaxed mb-6">
                                    Formulir ini digunakan untuk pendataan <strong>Anak Yatim yang Dhuafa</strong> dan
                                    <strong>Anak Dhuafa</strong> dalam rangka Program Santunan Ramadhan.
                                </p>

                                <!-- Kriteria -->
                                <div class="bg-emerald-50/80 rounded-2xl border border-emerald-100 p-5 text-left mb-6">
                                    <p class="font-semibold text-emerald-800 mb-3">Kriteria Penerima:</p>
                                    <ul class="space-y-2 text-slate-700">
                                        <li class="flex items-center gap-2">
                                            <span class="text-emerald-600">✔</span>
                                            Anak Yatim yang Dhuafa
                                        </li>
                                        <li class="flex items-center gap-2">
                                            <span class="text-emerald-600">✔</span>
                                            Anak Dhuafa
                                        </li>
                                        <li class="flex items-center gap-2">
                                            <span class="text-emerald-600">✔</span>
                                            Batas kelayakan santunan <strong>13 tahun 11 bulan 0 hari (inklusif)</strong>. Peserta di atas batas usia tetap dapat mendaftar.
                                        </li>
                                    </ul>
                                </div>
                                <!-- Penutup -->
                                <div class="text-slate-700 italic text-sm sm:text-base text-center space-y-3">
                                    <p class="font-semibold text-emerald-700">
                                        Program Santunan Ramadhan MRJ &amp; MTRJ<br>
                                        Tahun Program {{ $selectedYear }}
                                    </p>

                                    <p class="text-slate-600">
                                        Masjid Raudhotul Jannah &amp; Majelis Ta’lim Raudhotul Jannah
                                    </p>
                                </div>

                            </div>
                        </div>
                    </div>
                    <!-- Form -->
                    <form id="form-pendaftaran" class="space-y-7">

                        <div class="form-control">
                            <label class="label pb-1" for="tahun_program">
                                <span class="label-text font-semibold text-slate-800">Tahun Program <span class="text-red-500">*</span></span>
                            </label>
                            <select id="tahun_program" name="tahun_program" required
                                    class="w-full px-4 py-3.5 rounded-xl border-2 border-emerald-400 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 outline-none text-slate-900 bg-white">
                                @foreach($yearOptions as $year)
                                    <option value="{{ $year }}" @selected($year === $selectedYear)>{{ $year }}</option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-slate-500">Pendaftaran mengikuti Tahun Program Aktif {{ $selectedYear }}, terlepas dari tahun kalender saat ini.</p>
                        </div>

                        <!-- Sumber Informasi -->
                        <div class="form-control">
                            <label class="label pb-1">
                                <span class="label-text font-semibold text-slate-800">Penanggung Jawab Informasi <span class="text-red-500">*</span></span>
                            </label>
                            <div class="relative">
                                <input type="text" name="sumber_informasi" required
                                       class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                       placeholder="Penanggung Jawab Informasi"/>
                                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">🔍</span>
                            </div>
                        </div>

                        <!-- Nomor WA -->
                        <div class="form-control">
                            <label class="label pb-1">
                                <span class="label-text font-semibold text-slate-800">Nomor WA</span>
                            </label>
                            <div class="relative">
                                <input type="tel" name="no_wa"
                                       class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                       placeholder="08xxxxxxxxxx" pattern="^08[0-9]{8,13}$"/>
                                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">📱</span>
                            </div>
                        </div>

                        <!-- Kategori -->
                        <div class="form-control">
                            <label class="label pb-1">
                                <span class="label-text font-semibold text-slate-800">Kategori Penerima <span class="text-red-500">*</span></span>
                            </label>
                            <div class="relative">
                                <select name="kategori" required
                                        class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none text-slate-900 bg-white appearance-none">
                                    <option value="" disabled selected>Pilih salah satu</option>
                                    <option value="yatim_dhuafa">YATIM YANG DHUAFA</option>
                                    <option value="dhuafa">DHUAFA</option>
                                </select>
                                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">👶</span>
                                <span class="absolute right-4 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none">▼</span>
                            </div>
                        </div>

                        <!-- Nama Lengkap & Panggilan -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div class="form-control">
                                <label class="label pb-1">
                                    <span class="label-text font-semibold text-slate-800">Nama Lengkap Anak <span class="text-red-500">*</span></span>
                                </label>
                                <div class="relative">
                                    <input type="text" name="nama_lengkap" required
                                           class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                           placeholder="Nama lengkap anak"/>
                                    <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">👤</span>
                                </div>
                            </div>
                            <div class="form-control">
                                <label class="label pb-1">
                                    <span class="label-text font-semibold text-slate-800">Nama Panggilan</span>
                                </label>
                                <div class="relative">
                                    <input type="text" name="nama_panggilan"
                                           class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                           placeholder="Nama sehari-hari (misal: Adit)"/>
                                    <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">😊</span>
                                </div>
                            </div>
                        </div>

                        <!-- Jenis Kelamin -->
                        <div class="form-control">
                            <label class="label pb-1">
                                <span class="label-text font-semibold text-slate-800">Jenis Kelamin <span class="text-red-500">*</span></span>
                            </label>
                            <div class="relative">
                                <select name="jenis_kelamin" required
                                        class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none text-slate-900 bg-white appearance-none">
                                    <option value="" disabled selected>Pilih jenis kelamin</option>
                                    <option value="L">Laki-laki</option>
                                    <option value="P">Perempuan</option>
                                </select>
                                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">⚥</span>
                                <span class="absolute right-4 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none">▼</span>
                            </div>
                        </div>

                        <!-- Tanggal Lahir & Umur -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div class="form-control">
                                <label class="label pb-1">
                                    <span class="label-text font-semibold text-slate-800">Tanggal Lahir <span class="text-red-500">*</span></span>
                                </label>
                                <div class="relative">
                                    <input
                                        type="text"
                                        name="tanggal_lahir_text"
                                        id="tanggal_lahir_text"
                                        placeholder="05/15/2015"
                                        class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300
                                               focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200
                                               transition-all duration-300 outline-none text-slate-900 bg-white"
                                    />
                                    <input type="hidden" name="tanggal_lahir" id="tanggal_lahir_hidden" />
                                    <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">📅</span>
                                </div>
                                <label class="label">
                                    <span class="label-text-alt text-sm text-slate-500 italic">
                                        Ketik dengan format Hari/Bulan/Tahun<br>(contoh: 15/08/2015)
                                    </span>
                                </label>
                            </div>

                            <div class="form-control">
                                <label class="label pb-1">
                                    <span class="label-text font-semibold text-slate-800">Umur pada Tanggal Acuan Program <span class="text-red-500">*</span></span>
                                </label>
                                <div class="relative flex items-center gap-3">
                                    <!-- Input umur tetap editable seperti semula -->
                                    <input type="number" name="umur" id="umur" min="0" required
                                           class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300
                                                  focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200
                                                  transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                           placeholder="Akan otomatis ter-update" />
                                    <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">🎂</span>

                                    <!-- Badge detail umur (tahun, bulan, hari) - readonly & otomatis -->
                                    <select
                                        name="umur_satuan"
                                        id="umur_satuan"
                                        class="select select-bordered select-md hidden
                                                 !bg-emerald-600 !text-white
                                                 !border !border-emerald-700 p-2"
                                    >
                                        <option value="" disabled selected>Pilih satuan</option>
                                        <option value="tahun">Tahun</option>
                                        <option value="bulan">Bulan</option>
                                        <option value="hari">Hari</option>
                                    </select>

                                    <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">🎂</span>

                                    <span
                                      id="umurDetailBadge"
                                      class="badge bg-emerald-600 text-white badge-lg hidden whitespace-nowrap"
                                    ></span>

                                </div>

                                <!-- Helper -->
                                <label class="label">
                                    <span class="label-text-alt text-sm text-slate-500 italic" id="umurHelper">
                                        Akan otomatis ter-update jika tanggal lahir diisi
                                    </span>
                                </label>

                                <!-- Detail lengkap -->
                                <label class="label pt-0">
                                    <span class="label-text-alt text-sm font-semibold hidden"
                                          id="umurFullDetail">
                                    </span>
                                </label>
                            </div>
                        </div>

                        <!-- Nama Orang Tua & Pekerjaan -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div class="form-control">
                                <label class="label pb-1">
                                    <span class="label-text font-semibold text-slate-800">Nama Orang Tua / Wali <span class="text-red-500">*</span></span>
                                </label>
                                <div class="relative">
                                    <input type="text" name="nama_orang_tua" required
                                           class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                           placeholder="Nama ayah / ibu / wali"/>
                                    <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">👨‍👩‍👧</span>
                                </div>
                            </div>
                            <div class="form-control">
                                <label class="label pb-1">
                                    <span class="label-text font-semibold text-slate-800">Pekerjaan Orang Tua / Wali</span>
                                </label>
                                <div class="relative">
                                    <input type="text" name="pekerjaan_orang_tua"
                                           class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                           placeholder="Contoh: Buruh, Ibu Rumah Tangga, Wiraswasta"/>
                                    <span class="absolute left-4 top-1/2 -translate-y-1/2 text-emerald-600 text-xl pointer-events-none">💼</span>
                                </div>
                            </div>
                        </div>

                        <!-- Wilayah RT/RW -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div class="form-control">
                                <label class="label pb-1" for="rt">
                                    <span class="label-text font-semibold text-slate-800">RT <span class="font-normal text-slate-500">(opsional)</span></span>
                                </label>
                                <input type="text" name="rt" id="rt" maxlength="5" inputmode="numeric"
                                       class="w-full px-4 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                       placeholder="Contoh: 006" />
                                <p class="mt-1 text-xs text-slate-500">Opsional. Isi RT tempat tinggal anak apabila diketahui. Angka nol di depan tetap disimpan.</p>
                            </div>
                            <div class="form-control">
                                <label class="label pb-1" for="rw">
                                    <span class="label-text font-semibold text-slate-800">RW <span class="font-normal text-slate-500">(opsional)</span></span>
                                </label>
                                <input type="text" name="rw" id="rw" maxlength="5" inputmode="numeric"
                                       class="w-full px-4 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                       placeholder="Contoh: 007" />
                                <p class="mt-1 text-xs text-slate-500">Opsional. Isi RW tempat tinggal anak apabila diketahui. Angka nol di depan tetap disimpan.</p>
                            </div>
                        </div>

                        <div class="form-control">
                            <label class="label pb-1" for="nama_rt">
                                <span class="label-text font-semibold text-slate-800">Nama RT / Koordinator <span class="font-normal text-slate-500">(opsional)</span></span>
                            </label>
                            <input type="text" name="nama_rt" id="nama_rt" maxlength="150"
                                   class="w-full px-4 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white"
                                   placeholder="Contoh: Pak Parno" />
                            <p class="mt-1 text-xs text-slate-500">Opsional. Isi nama atau koordinator RT apabila diketahui.</p>
                        </div>

                        <!-- Alamat -->
                        <div class="form-control">
                            <label class="label pb-1">
                                <span class="label-text font-semibold text-slate-800">Alamat Lengkap <span class="text-red-500">*</span></span>
                            </label>
                            <div class="relative">
                                <textarea name="alamat" rows="3" required
                                          class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white resize-none"
                                          placeholder="Contoh: Jl. Merdeka No. 45, Kel. Sukamaju, Kec. Cibeureum, Kota Tasikmalaya"></textarea>
                                <span class="absolute left-4 top-4 text-emerald-600 text-xl pointer-events-none">🏠</span>
                            </div>
                        </div>

                        <!-- Catatan Tambahan -->
                        <div class="form-control">
                            <label class="label pb-1">
                                <span class="label-text font-semibold text-slate-800">Keterangan Tambahan</span>
                            </label>
                            <div class="relative">
                                <textarea name="catatan_tambahan" rows="4"
                                          class="w-full px-12 py-3.5 rounded-xl border-2 border-slate-300 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-200 transition-all duration-300 outline-none placeholder-slate-400 text-slate-900 bg-white resize-none"
                                          placeholder="Catatan Tambahan"></textarea>
                                <span class="absolute left-4 top-4 text-emerald-600 text-xl pointer-events-none">📝</span>
                            </div>
                        </div>

                        <!-- Submit -->
                        <div class="pt-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                            <button type="submit" id="btn-submit"
                                    class="px-10 py-4 bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-700 hover:to-teal-700 text-white font-bold rounded-full shadow-lg hover:shadow-xl transition transform hover:-translate-y-1 text-base w-full sm:w-auto">
                                Kirim Pendaftaran
                            </button>
                            <div id="formStatus" class="text-sm text-slate-600"></div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Info Bawah -->
            <div class="text-center mt-8 text-slate-600 text-sm">
                Terima kasih atas kepercayaan Anda.<br>
                Data akan diverifikasi oleh panitia. Semoga Ramadhan penuh berkah!
            </div>
        </div>
    </div>
</section>
@endsection

@include('masjid.mrj.guest.pendaftaran.age-helper')
@php($ageBounds = app(\App\Services\SantunanAgeValidationService::class)->bounds($ageSetting))
@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
$(document).ready(function () {
    // =====================================
    // Masking Hari/Bulan/Tahun + Hitung Umur Detail + Badge
    // =====================================
    const tglInput = $('#tanggal_lahir_text');
    const tglHidden = $('#tanggal_lahir_hidden');
    const umurInput = $('#umur');
    const umurHelper = $('#umurHelper');
    const umurDetailBadge = $('#umurDetailBadge');
    const umurSatuan = $('#umur_satuan');
    const umurFullDetail = $('#umurFullDetail');
    const ageBounds = @json($ageBounds);

    // Masking input tanggal
    tglInput.on('input', function(e) {
        this.setCustomValidity('');
        let value = e.target.value.replace(/\D/g, '');
        if (value.length > 8) value = value.substring(0, 8);
        if (value.length > 4) value = value.substring(0,2) + '/' + value.substring(2,4) + '/' + value.substring(4);
        else if (value.length > 2) value = value.substring(0,2) + '/' + value.substring(2);
        e.target.value = value;

        if (value.length === 10) {
            const parts = value.split('/');
            const dd = parts[0].padStart(2, '0');
            const mm = parts[1].padStart(2, '0');
            const yyyy = parts[2];
            tglHidden.val(`${yyyy}-${mm}-${dd}`);
            umurSatuan.prop('disabled', true).addClass('hidden');
            hitungUmurDetail();
        } else {
            tglHidden.val('');
            umurInput.val('').prop('readonly', false);
            umurSatuan.prop('disabled', false).removeClass('hidden');
            syncManualAgeLimit();
            umurHelper.text('Akan otomatis ter-update jika tanggal lahir diisi');
            umurDetailBadge.addClass('hidden');
            umurFullDetail.addClass('hidden').text('');
        }
    });

    function syncManualAgeLimit() {
        umurInput.removeAttr('max');
    }
    umurSatuan.off('change.santunanAgeUnit').on('change.santunanAgeUnit', function () {
        syncManualAgeLimit();
        if (!tglHidden.val()) umurInput.trigger('input');
    });

    // Fungsi hitung umur detail + badge (tahun + bulan + hari)
    function hitungUmurDetail() {

        const value = tglHidden.val();
        if (!value) {
            umurInput.val('');
            umurDetailBadge.addClass('hidden');
            umurFullDetail.addClass('hidden');
            return;
        }

        const evaluation = window.SantunanAge.evaluate(value, ageBounds);
        tglInput[0].setCustomValidity(evaluation.input_valid ? '' : evaluation.error);
        if (evaluation.years === undefined) {
            umurInput.val(''); umurHelper.text(evaluation.error).addClass('text-red-600');
            umurDetailBadge.addClass('hidden'); return;
        }
        const {years, months, days} = evaluation;
        umurInput.prop('readonly', true);

        // ===============================
        // Set input umur utama
        // ===============================
        if (years >= 1) {
            umurInput.val(years);
            umurSatuan.val('tahun').addClass('hidden');
        } else if (months >= 1) {
            umurInput.val(months);
            umurSatuan.val('bulan').addClass('hidden');
        } else {
            umurInput.val(days);
            umurSatuan.val('hari').addClass('hidden');
        }
        syncManualAgeLimit();

        // ===============================
        // Badge tetap hanya satuan
        // ===============================
        let badgeText = '';
        if (years >= 1) badgeText = 'Tahun';
        else if (months >= 1) badgeText = 'Bulan';
        else badgeText = 'Hari';

        umurDetailBadge
            .text(badgeText)
            .removeClass('hidden badge-error')
            .addClass('badge-success');

        // ===============================
        // Detail lengkap
        // ===============================
        let fullText = `${years} Tahun ${months} Bulan ${days} Hari`;

        umurFullDetail
            .removeClass('hidden text-red-600 text-emerald-600')
            .text(fullText);

        // ===============================
        // Batas tanggal lahir berasal dari helper backend yang sama.
        // ==============================
        const isValid = evaluation.valid;

        if (!isValid) {

            umurHelper
                .removeClass('text-emerald-600')
                .addClass('text-red-600')
                .text(evaluation.error);

            umurFullDetail
                .removeClass('text-emerald-600')
                .addClass('text-red-600');

            umurDetailBadge
                .removeClass('badge-success')
                .addClass('badge-error');

        } else {

            umurHelper
                .removeClass('text-red-600')
                .addClass('text-emerald-600')
                .text(`Umur dihitung pada tanggal acuan ${ageBounds.reference_date}; batas kelayakan santunan ${ageBounds.limit_label}.`);

            umurFullDetail
                .removeClass('text-red-600')
                .addClass('text-emerald-600');

            umurDetailBadge
                .removeClass('badge-error')
                .addClass('badge-success');
        }
    }

    // Jika user isi umur manual → tetap update badge (opsional, bisa dihapus jika ingin strict otomatis)
    umurInput.on('input', function () {
        const val = $(this).val().trim();
        const tanggalAda = !!tglHidden.val();

        // Case: tanggal lahir TIDAK ada → manual input
        if (!tanggalAda && val !== '') {
            umurSatuan.prop('disabled', false).removeClass('hidden');
            syncManualAgeLimit();
            umurHelper
                .text('Umur diisi manual, silakan pilih satuan')
                .removeClass('text-red-600')
                .addClass('text-amber-700');
            const limit = ageBounds.manual_limits[umurSatuan.val()];
            if (limit !== undefined && Number(val) > limit) {
                umurHelper.text(`Usia manual melebihi batas kelayakan santunan ${ageBounds.limit_label}. Pendaftaran tetap dapat dilanjutkan; data akan diverifikasi.`);
            }
            umurDetailBadge.addClass('hidden');
            return;
        }

        // Case: tanggal lahir ADA → auto hitung
        if (tanggalAda && val !== '') {
            umurSatuan.addClass('hidden');
            umurHelper
                .text('Umur dihitung otomatis dari tanggal lahir')
                .removeClass('text-amber-700 text-red-600');
            return;
        }

        // Default
        umurHelper
            .text('Akan otomatis ter-update jika tanggal lahir diisi')
            .removeClass('text-amber-700 text-red-600');

        umurDetailBadge.addClass('hidden');
    });

    // Reset form
    $('#form-pendaftaran').on('reset', function() {
        setTimeout(() => {
            tglInput[0].setCustomValidity('');
            umurInput.val('').prop('readonly', false);
            umurHelper.text('Akan otomatis ter-update jika tanggal lahir diisi')
                      .removeClass('text-red-600 text-amber-700');
            umurDetailBadge.addClass('hidden');
            umurSatuan
                .prop('disabled', false)
                .addClass('hidden');
            syncManualAgeLimit();
        }, 100);
    });

    // Submit AJAX (sama seperti sebelumnya)
    let registrationSubmitting = false;
    $('#form-pendaftaran').on('submit', function(e) {
        e.preventDefault();
        if (registrationSubmitting) return;

        const $btn = $('#btn-submit');
        const originalText = $btn.text();
        const tglText = tglInput.val().trim();
        const umurVal = umurInput.val().trim();

        if (tglText === '' && umurVal === '') {
            Swal.fire({
                icon: 'warning',
                title: 'Perhatian',
                text: 'Harap isi Tanggal Lahir atau Umur',
                confirmButtonColor: '#059669'
            });
            return;
        }

        if (tglText !== '' && tglText.length !== 10) {
            Swal.fire({
                icon: 'error',
                title: 'Format Tanggal Salah',
                text: 'Gunakan format Hari/Bulan/Tahun (contoh: 15/08/2015)',
                confirmButtonColor: '#dc2626'
            });
            return;
        }

        if (tglHidden.val()) {
            const evaluation = window.SantunanAge.evaluate(tglHidden.val(), ageBounds);
            if (!evaluation.input_valid) { Swal.fire('Tanggal lahir tidak valid', evaluation.error, 'warning'); return; }
        }

        registrationSubmitting = true;
        $btn.prop('disabled', true)
            .html('<span class="loading loading-spinner loading-md mr-2"></span> Mengirim...')
            .addClass('opacity-80 cursor-not-allowed');

        $.ajax({
            url: '{{ route("santunan-ramadhan.submit") }}',
            method: 'POST',
            data: $(this).serialize(),
            headers: {
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            },
            success: function(res) {
                if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Alhamdulillah!',
                        text: res.message,
                        confirmButtonColor: '#059669',
                        confirmButtonText: 'OK'
                    }).then(() => {
                        $('#form-pendaftaran')[0].reset();
                        hitungUmurDetail(); // reset juga hitung ulang
                    });
                }
            },
            error: function(xhr) {
                let msg = 'Terjadi kesalahan. Silakan coba lagi.';
                if (xhr.status === 422) {
                    msg = Object.values(xhr.responseJSON.errors || {}).flat().join('<br>');
                } else if (xhr.responseJSON?.message) {
                    msg = xhr.responseJSON.message;
                }
                Swal.fire({
                    icon: 'error',
                    title: 'Gagal Mengirim',
                    html: msg,
                    confirmButtonColor: '#dc2626'
                });
            },
            complete: function() {
                registrationSubmitting = false;
                $btn.prop('disabled', false)
                    .text(originalText)
                    .removeClass('opacity-80 cursor-not-allowed');
            }
        });
    });

    // Hapus highlight error
    $('#form-pendaftaran').on('input change', 'input, select, textarea', function() {
        $(this).removeClass('border-red-500');
    });
});
</script>
@endpush
