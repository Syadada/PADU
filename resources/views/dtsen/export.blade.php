@extends('layouts.app')

@section('content')
<div class="space-y-6">

    <!-- 1. HEADER BANNER UTAMA -->
    <div class="p-5 sm:p-6 bg-white rounded-2xl border border-slate-200 shadow-xs flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="flex items-center gap-3">
            <span class="w-12 h-12 rounded-2xl bg-emerald-50 text-emerald-600 text-2xl font-bold flex items-center justify-center border border-emerald-100 shadow-2xs">
                <i class="fi fi-rr-download"></i>
            </span>
            <div>
                <div class="flex items-center gap-2">
                    <h2 class="text-xl font-extrabold text-slate-900 tracking-tight">Pusat Ekspor & Pengunduhan Data</h2>
                    <span class="px-2 py-0.5 text-[10px] font-black uppercase bg-emerald-100 text-emerald-800 rounded-md">ZIP PACKAGE</span>
                </div>
                <p class="text-xs text-slate-500 mt-0.5">
                    Kemas data ke berkas arsip <strong>.ZIP</strong> memuat berkas data (<strong>CSV</strong> atau <strong>Excel / XLSX</strong>) serta dokumen <strong>metadata.txt</strong> resmi BSSN & UU PDP.
                </p>
            </div>
        </div>

        <div class="flex items-center gap-2">
            <a href="{{ route('dtsen.data', request()->all()) }}" 
               class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-extrabold text-xs rounded-xl border border-slate-300 shadow-xs transition-all flex items-center gap-1.5 cursor-pointer">
                <i class="fi fi-rr-arrow-left"></i> <span>Kembali ke Tabel Data</span>
            </a>
        </div>
    </div>

    <!-- 2. STATUS SCOPE DATA AKTIF -->
    @if(!empty($activeFilters))
        <div class="p-4 bg-blue-50 border border-blue-200 rounded-2xl flex flex-col md:flex-row md:items-center justify-between gap-3 text-xs">
            <div class="space-y-1">
                <div class="font-extrabold text-blue-900 flex items-center gap-2">
                    <i class="fi fi-rr-filter text-blue-600"></i>
                    <span>Scope Hasil Pencarian & Filter Aktif Terdeteksi</span>
                </div>
                <div class="flex flex-wrap items-center gap-1.5 text-blue-800">
                    <span>Target Ekspor:</span>
                    <strong class="text-slate-900 bg-white px-2 py-0.5 rounded-lg border border-blue-200">{{ number_format($filteredRows) }} dari {{ number_format($totalRows) }} baris data</strong>
                    @if($search)
                        <span class="bg-blue-100 text-blue-900 px-2 py-0.5 rounded-md font-medium">Kata Kunci: "<strong>{{ $search }}</strong>"</span>
                    @endif
                    @if($qualityStatus && $qualityStatus !== 'semua')
                        <span class="bg-blue-100 text-blue-900 px-2 py-0.5 rounded-md font-medium">Status: <strong>{{ $qualityStatus }}</strong></span>
                    @endif
                    @if($desil && $desil !== 'semua')
                        <span class="bg-blue-100 text-blue-900 px-2 py-0.5 rounded-md font-medium">Desil: <strong>{{ $desil }}</strong></span>
                    @endif
                    @foreach($extraActiveFilters as $filter)
                        <span class="bg-blue-100 text-blue-900 px-2 py-0.5 rounded-md font-medium">{{ $filter['label'] }}: <strong>{{ $filter['value'] }}</strong></span>
                    @endforeach
                </div>
            </div>
            <a href="{{ route('dtsen.export-page') }}" class="text-[11px] font-bold text-blue-700 hover:text-blue-900 underline whitespace-nowrap self-start md:self-auto">
                Reset ke Seluruh Master Data
            </a>
        </div>
    @else
        <div class="p-4 bg-slate-100 border border-slate-200 rounded-2xl flex items-center justify-between gap-3 text-xs text-slate-700">
            <div class="flex items-center gap-2">
                <i class="fi fi-rr-database text-slate-500 text-sm"></i>
                <span>Mengekspor dari basis data utama: <strong>{{ number_format($totalRows) }} baris data master aktif</strong>.</span>
            </div>
            <span class="text-[11px] font-mono font-bold text-slate-500">Semua Data</span>
        </div>
    @endif

    <!-- 3. PRATINJAU DATA DAN VARIABEL YANG AKAN DIEKSPOR -->
    <section class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
        <div class="p-5 border-b border-slate-100">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h3 class="font-extrabold text-slate-900">Pratinjau isi ekspor</h3>
                    <p class="text-xs text-slate-500 mt-1">Paket akan memuat {{ count($exportVariableLabels) }} kolom termasuk status QC dan rincian temuannya, serta {{ number_format($filteredRows) }} baris yang cocok dengan pencarian/filter aktif.</p>
                </div>
                <span class="px-2.5 py-1 rounded-lg bg-blue-50 border border-blue-100 text-blue-800 text-[11px] font-bold">
                    {{ count($exportPreviewRows) }} baris contoh
                </span>
            </div>

            <details class="mt-4 group">
                <summary class="cursor-pointer text-xs font-bold text-blue-700 hover:text-blue-900">
                    Lihat daftar semua {{ count($exportVariableLabels) }} variabel yang diekspor
                </summary>
                <div class="mt-3 max-h-52 overflow-y-auto rounded-xl border border-slate-200 bg-slate-50 p-3 flex flex-wrap gap-1.5">
                    @foreach($exportVariableLabels as $column => $label)
                        <span class="px-2 py-1 rounded-md bg-white border border-slate-200 text-[10px] text-slate-700" title="{{ $column }}">{{ $label }}</span>
                    @endforeach
                </div>
            </details>
        </div>

        @if(!empty($exportPreviewRows) && !empty($exportPreviewColumns))
            <div class="px-5 py-3 bg-amber-50 border-b border-amber-100 text-[11px] text-amber-900">
                Pratinjau menampilkan hingga 8 kolom dari daftar ekspor di atas. NIK/KK disamarkan di pratinjau, tetapi nilai di dalam berkas ekspor mengikuti data tersimpan.
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-xs">
                    <thead class="bg-slate-50 text-slate-600 border-b border-slate-200">
                        <tr>
                            <th class="px-4 py-2.5 font-bold">Contoh</th>
                            @foreach($exportPreviewColumns as $column)
                                <th class="px-5 py-3 font-bold min-w-[180px] max-w-[300px]">{{ $exportVariableLabels[$column] ?? $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($exportPreviewRows as $index => $row)
                            <tr>
                                <td class="px-4 py-2 text-slate-400">{{ $index + 1 }}</td>
                                @foreach($exportPreviewColumns as $column)
                                    <td class="px-5 py-3 text-slate-800 min-w-[180px] max-w-[300px] break-words {{ strtolower((string) $column) === 'quality_issues' ? 'max-h-20 overflow-y-auto align-top' : '' }}" title="{{ $row[$column] ?? '—' }}">{{ $row[$column] ?? '—' }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="px-5 py-6 text-sm text-slate-500">Tidak ada baris yang cocok, jadi belum ada data contoh untuk ditampilkan.</div>
        @endif
    </section>

    <!-- 4. KARTU PILIHAN EKSPOR (2 PILIHAN UTAMA) -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

        <!-- OPSI 1: EKSPOR HASIL PENCARIAN & FILTER TERPILIH (PAKET ZIP) -->
        <div class="bg-white rounded-2xl border-2 border-emerald-500/60 shadow-md p-6 space-y-5 flex flex-col justify-between relative overflow-hidden">
            <div class="absolute top-0 right-0 bg-emerald-600 text-white text-[10px] font-black uppercase px-3 py-1 rounded-bl-xl tracking-wider">
                Direkomendasikan
            </div>

            <div class="space-y-4">
                <div class="flex items-center gap-3">
                    <span class="w-10 h-10 rounded-xl bg-emerald-100 text-emerald-700 font-bold flex items-center justify-center text-lg shrink-0">
                        <i class="fi fi-rr-search-alt"></i>
                    </span>
                    <div>
                        <h3 class="text-base font-extrabold text-slate-900">1. Ekspor Hasil Pencarian (Paket ZIP)</h3>
                        <p class="text-xs text-slate-500">Hanya mengunduh baris data yang cocok dengan pencarian dan filter aktif Anda saat ini.</p>
                    </div>
                </div>

                <div class="p-3.5 bg-slate-50 rounded-xl border border-slate-200 text-xs space-y-1.5 font-mono">
                    <div class="flex justify-between items-center text-slate-700 font-sans">
                        <span>Jumlah Baris yang Diekspor:</span>
                        <strong class="text-emerald-700 font-mono text-sm">{{ number_format($filteredRows) }} Baris</strong>
                    </div>
                    <div class="flex justify-between items-center text-slate-500 text-[11px]">
                        <span>Isi Paket Arsip ZIP:</span>
                        <span class="text-slate-800 font-sans font-bold">1 File Data + 1 File Metadata.txt</span>
                    </div>
                </div>

                <form action="{{ route('dtsen.export-search') }}" method="GET" class="space-y-4">
                    <!-- Forward query params -->
                    <input type="hidden" name="search" value="{{ $search }}">
                    <input type="hidden" name="search_by" value="{{ $searchBy }}">
                    <input type="hidden" name="bulk_search" value="{{ $bulkSearch }}">
                    <input type="hidden" name="bulk_field" value="{{ $bulkField }}">
                    <input type="hidden" name="quality_status" value="{{ $qualityStatus }}">
                    <input type="hidden" name="desil" value="{{ $desil }}">
                    <input type="hidden" name="order_by" value="{{ $orderBy }}">

                    @foreach(request()->query() as $qk => $qv)
                        @if(!in_array($qk, ['page', 'search', 'search_by', 'bulk_search', 'bulk_field', 'desil', 'quality_status', 'order_by', 'format', 'qc_output', '_token']) && !empty($qv))
                            <input type="hidden" name="{{ $qk }}" value="{{ is_array($qv) ? implode(',', $qv) : $qv }}">
                        @endif
                    @endforeach

                    <div class="space-y-2">
                        <label class="block text-xs font-bold text-slate-800 uppercase">Simpan hasil QC di</label>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <label class="p-2.5 rounded-xl border border-slate-200 bg-slate-50 flex items-start gap-2 cursor-pointer">
                                <input type="radio" name="qc_output" value="data" checked class="mt-0.5 accent-blue-600">
                                <span class="text-xs text-slate-700">Kolom CSV / Excel</span>
                            </label>
                            <label class="p-2.5 rounded-xl border border-slate-200 bg-slate-50 flex items-start gap-2 cursor-pointer">
                                <input type="radio" name="qc_output" value="qc_txt" class="mt-0.5 accent-blue-600">
                                <span class="text-xs text-slate-700">File QC.txt di ZIP</span>
                            </label>
                        </div>
                    </div>

                    <!-- Pilihan Format Berkas Data di Dalam ZIP -->
                    <div class="space-y-2">
                        <label class="block text-xs font-bold text-slate-800 uppercase tracking-wider">Pilih Format Data di Dalam ZIP:</label>
                        <div class="grid grid-cols-2 gap-3">
                            <label class="p-3 rounded-xl border border-slate-200 bg-slate-50 hover:bg-emerald-50 cursor-pointer flex flex-col items-center justify-center text-center transition-all">
                                <input type="radio" name="format" value="xlsx" checked class="mb-1.5 accent-emerald-600">
                                <span class="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                                    <i class="fi fi-rr-file-excel text-emerald-600"></i> Excel (.xlsx)
                                </span>
                                <span class="text-[10px] text-slate-500 mt-0.5">Format Standar Laporan</span>
                            </label>

                            <label class="p-3 rounded-xl border border-slate-200 bg-slate-50 hover:bg-blue-50 cursor-pointer flex flex-col items-center justify-center text-center transition-all">
                                <input type="radio" name="format" value="csv" class="mb-1.5 accent-blue-600">
                                <span class="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                                    <i class="fi fi-rr-file-spreadsheet text-blue-600"></i> CSV File (.csv)
                                </span>
                                <span class="text-[10px] text-slate-500 mt-0.5">Ukuran Ringan & Cepat</span>
                            </label>
                        </div>
                    </div>

                    <button type="submit" 
                            class="w-full py-3 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-sm shadow-md transition-all flex items-center justify-center gap-2 cursor-pointer"
                            @if($filteredRows === 0) disabled title="Tidak ada data untuk diekspor" @endif>
                        <i class="fi fi-rr-download text-base"></i>
                        <span>Unduh Paket ZIP Hasil Pencarian</span>
                    </button>
                </form>
            </div>
        </div>

        <!-- OPSI 2: EKSPOR SELURUH MASTER DATA (AS-IS / CLEANED) -->
        <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-6 space-y-5 flex flex-col justify-between">
            <div class="space-y-4">
                <div class="flex items-center gap-3">
                    <span class="w-10 h-10 rounded-xl bg-blue-100 text-blue-700 font-bold flex items-center justify-center text-lg shrink-0">
                        <i class="fi fi-rr-database"></i>
                    </span>
                    <div>
                        <h3 class="text-base font-extrabold text-slate-900">2. Ekspor Data Hasil Filter (Paket ZIP)</h3>
                        <p class="text-xs text-slate-500">Mengekspor seluruh baris yang cocok dengan pencarian dan filter aktif ({{ number_format($filteredRows) }} dari {{ number_format($totalRows) }} baris) ke folder <code>src-export/</code>.</p>
                    </div>
                </div>

                <form action="{{ route('dtsen.export-search') }}" method="GET" class="space-y-4">
                    <input type="hidden" name="search" value="{{ $search }}">
                    <input type="hidden" name="search_by" value="{{ $searchBy }}">
                    <input type="hidden" name="bulk_search" value="{{ $bulkSearch }}">
                    <input type="hidden" name="bulk_field" value="{{ $bulkField }}">
                    <input type="hidden" name="quality_status" value="{{ is_array($qualityStatus) ? implode(',', $qualityStatus) : $qualityStatus }}">
                    <input type="hidden" name="desil" value="{{ is_array($desil) ? implode(',', $desil) : $desil }}">
                    <input type="hidden" name="order_by" value="{{ $orderBy }}">

                    @foreach(request()->query() as $qk => $qv)
                        @if(!in_array($qk, ['page', 'search', 'search_by', 'bulk_search', 'bulk_field', 'desil', 'quality_status', 'order_by', 'format', 'mode', 'qc_output', '_token']) && !empty($qv))
                            <input type="hidden" name="{{ $qk }}" value="{{ is_array($qv) ? implode(',', $qv) : $qv }}">
                        @endif
                    @endforeach

                    <!-- Pilihan Mode Ekspor -->
                    <div class="space-y-2">
                        <label class="block text-xs font-bold text-slate-800 uppercase tracking-wider">Pilih Mode Pembersihan:</label>
                        <div class="space-y-2">
                            <label class="p-2.5 rounded-xl border border-slate-200 bg-slate-50 hover:bg-blue-50 cursor-pointer flex items-start gap-2.5 transition-colors">
                                <input type="radio" name="mode" value="as_is" checked class="mt-0.5 accent-blue-600">
                                <div>
                                    <strong class="block text-xs text-slate-900">Mode A: Ekspor As-Is (+ Catatan Error Audit)</strong>
                                    <p class="text-[11px] text-slate-500">Seluruh data apa adanya dengan kolom rincian temuan error.</p>
                                </div>
                            </label>

                            <label class="p-2.5 rounded-xl border border-slate-200 bg-slate-50 hover:bg-emerald-50 cursor-pointer flex items-start gap-2.5 transition-colors">
                                <input type="radio" name="mode" value="cleaned_only" class="mt-0.5 accent-emerald-600">
                                <div>
                                    <strong class="block text-xs text-slate-900">Mode B: Cleaned Only (Data Cacat Dibuang)</strong>
                                    <p class="text-[11px] text-slate-500">Hanya mengekspor baris data yang Valid.</p>
                                </div>
                            </label>
                        </div>
                    </div>

                    <div class="space-y-2">
                        <label class="block text-xs font-bold text-slate-800 uppercase">Simpan hasil QC di</label>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <label class="p-2.5 rounded-xl border border-slate-200 bg-slate-50 flex items-start gap-2 cursor-pointer">
                                <input type="radio" name="qc_output" value="data" checked class="mt-0.5 accent-blue-600">
                                <span class="text-xs text-slate-700">Kolom CSV / Excel</span>
                            </label>
                            <label class="p-2.5 rounded-xl border border-slate-200 bg-slate-50 flex items-start gap-2 cursor-pointer">
                                <input type="radio" name="qc_output" value="qc_txt" class="mt-0.5 accent-blue-600">
                                <span class="text-xs text-slate-700">File QC.txt di ZIP</span>
                            </label>
                        </div>
                    </div>

                    <!-- Pilihan Format Berkas Data di Dalam ZIP -->
                    <div class="space-y-2">
                        <label class="block text-xs font-bold text-slate-800 uppercase tracking-wider">Pilih Format Data di Dalam ZIP:</label>
                        <div class="grid grid-cols-2 gap-3">
                            <label class="p-3 rounded-xl border border-slate-200 bg-slate-50 hover:bg-emerald-50 cursor-pointer flex flex-col items-center justify-center text-center transition-all">
                                <input type="radio" name="format" value="xlsx" checked class="mb-1.5 accent-emerald-600">
                                <span class="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                                    <i class="fi fi-rr-file-excel text-emerald-600"></i> Excel (.xlsx)
                                </span>
                            </label>

                            <label class="p-3 rounded-xl border border-slate-200 bg-slate-50 hover:bg-blue-50 cursor-pointer flex flex-col items-center justify-center text-center transition-all">
                                <input type="radio" name="format" value="csv" class="mb-1.5 accent-blue-600">
                                <span class="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                                    <i class="fi fi-rr-file-spreadsheet text-blue-600"></i> CSV File (.csv)
                                </span>
                            </label>
                        </div>
                    </div>

                    <button type="submit" 
                            class="w-full py-3 px-4 rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-extrabold text-sm shadow-md transition-all flex items-center justify-center gap-2 cursor-pointer"
                            @if($totalRows === 0) disabled title="Belum ada data untuk diekspor" @endif>
                        <i class="fi fi-rr-box-alt text-base"></i>
                        <span>Proses Ekspor Master Data ke src-export/</span>
                    </button>
                </form>
            </div>
        </div>

    </div>

    <!-- 5. RIWAYAT BERKAS EKSPOR DI FOLDER SRC-EXPORT/ -->
    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
        <div class="p-5 border-b border-slate-100 flex items-center justify-between gap-3">
            <div class="flex items-center gap-2.5">
                <span class="w-8 h-8 rounded-xl bg-slate-100 text-slate-700 flex items-center justify-center font-bold">
                    <i class="fi fi-rr-folder"></i>
                </span>
                <div>
                    <h3 class="font-extrabold text-slate-900 text-sm">Daftar Berkas Hasil Ekspor (Folder src-export/)</h3>
                    <p class="text-[11px] text-slate-500">Berkas paket ZIP yang telah dihasilkan dan tersimpan di server.</p>
                </div>
            </div>

            <div class="flex items-center gap-2">
                <a href="{{ route('dtsen.export-errors') }}" 
                   class="px-3 py-1.5 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 rounded-xl text-xs font-bold transition-all flex items-center gap-1"
                   title="Unduh laporan audit baris error">
                    <i class="fi fi-rr-triangle-warning text-xs"></i> <span>Unduh Audit Error (.csv)</span>
                </a>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-slate-600 uppercase text-[10px] font-black border-b border-slate-200">
                    <tr>
                        <th class="py-3 px-4">Nama Berkas</th>
                        <th class="py-3 px-4">Format</th>
                        <th class="py-3 px-4">Ukuran</th>
                        <th class="py-3 px-4">Waktu Pembuatan</th>
                        <th class="py-3 px-4 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($exportFiles as $file)
                        <tr class="hover:bg-slate-50/80 transition-colors">
                            <td class="py-3 px-4 font-mono font-bold text-slate-900 flex items-center gap-2">
                                <i class="fi {{ $file['ext'] === 'zip' ? 'fi-rr-box-alt text-amber-500' : ($file['ext'] === 'xlsx' ? 'fi-rr-file-excel text-emerald-600' : 'fi-rr-file-spreadsheet text-blue-600') }} text-sm"></i>
                                <span>{{ $file['name'] }}</span>
                            </td>
                            <td class="py-3 px-4">
                                <span class="px-2 py-0.5 rounded text-[10px] font-mono font-black uppercase {{ $file['ext'] === 'zip' ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700' }}">
                                    {{ strtoupper($file['ext']) }}
                                </span>
                            </td>
                            <td class="py-3 px-4 font-mono text-slate-600">{{ $file['size_formatted'] }}</td>
                            <td class="py-3 px-4 font-mono text-slate-500 text-[11px]">{{ $file['modified_at'] }}</td>
                            <td class="py-3 px-4 text-center">
                                <a href="{{ route('dtsen.export.download', ['filename' => $file['name']]) }}" 
                                   class="px-3 py-1 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 rounded-lg text-xs font-bold transition-all inline-flex items-center gap-1 cursor-pointer">
                                    <i class="fi fi-rr-download text-xs"></i> <span>Unduh</span>
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="py-8 text-center text-slate-400">
                                <i class="fi fi-rr-folder-open text-2xl block mb-1"></i>
                                <span>Belum ada berkas hasil ekspor di folder <code>src-export/</code>. Silakan pilih salah satu opsi ekspor di atas.</span>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

</div>
@endsection
