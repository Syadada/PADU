@extends('layouts.app')

@section('content')
<style>
    @@media (hover: hover) and (pointer: fine) {
        .data-row-action {
            opacity: 0;
            pointer-events: none;
            transition: opacity 120ms ease;
        }
        .data-table-row:hover .data-row-action,
        .data-table-row:focus-within .data-row-action {
            opacity: 1;
            pointer-events: auto;
        }
    }
    @@media (prefers-reduced-motion: reduce) {
        .data-row-action { transition: none; }
    }
</style>
<script>
    window.PADU_ALL_COL_KEYS = @json(array_keys($activeColumnsMap));
    window.PADU_FOCUS_COLS = @json($focusColumns ?? ($aggregateInsight['focus_columns'] ?? []));
</script>
<div class="space-y-6" x-data="dtsenDataPageApp(window.PADU_ALL_COL_KEYS, window.PADU_FOCUS_COLS)">
    
    <!-- BAR PENGALIH & PEMBACA DATASET LANGSUNG (TERMASUK EKSTRAKSI OTOMATIS ARSIP ZIP) -->
    <div class="p-3.5 sm:p-4 bg-slate-50 border border-slate-200/90 rounded-2xl flex flex-col md:flex-row items-stretch md:items-center justify-between gap-3 shadow-2xs">
        <div class="flex flex-wrap items-center gap-2.5 flex-1 min-w-0">
            <span class="px-2.5 py-1 rounded-lg bg-blue-100/90 text-blue-900 text-xs font-black uppercase tracking-wider flex items-center gap-1.5 shrink-0">
                <i class="fi fi-rr-database"></i> Dataset Aktif
            </span>
            <div class="text-xs font-bold text-slate-700 truncate max-w-xs" title="{{ $activeDatasetFile ?? 'Belum ada dataset yang dimuat' }}">
                <span class="font-mono text-slate-900 bg-white px-2.5 py-1 rounded-lg border border-slate-200 inline-block truncate max-w-full">
                    {{ $activeDatasetFile ?? 'Belum Dimuat' }}
                </span>
            </div>
            @if(!empty($srcDtsenFiles) && count($srcDtsenFiles) > 0)
                <form action="{{ route('dtsen.import-local') }}" method="POST" class="inline-flex items-center gap-1.5" id="quickDatasetForm" @submit.prevent="window.paduApp.startLocalImportSubmit($event)">
                    @csrf
                    <select name="selected_file" 
                            onchange="if(confirm('Muat dataset ini ke Data Master? (Jika berkas ZIP, sistem akan otomatis mengekstrak & melatih metadata)')) { this.form.requestSubmit(); }"
                            aria-label="Pilih Dataset dari src-dtsen" 
                            class="px-3 py-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 font-bold text-xs cursor-pointer outline-none focus:border-blue-500 shadow-2xs transition-all">
                        <option value="" disabled {{ empty($activeDatasetFile) ? 'selected' : '' }}>-- Ganti Dataset dari src-dtsen/ --</option>
                        @foreach($srcDtsenFiles as $f)
                            <option value="{{ $f['name'] }}" {{ ($activeDatasetFile ?? '') === $f['name'] ? 'selected' : '' }}>
                                {{ $f['extension'] === 'zip' ? '📦 [ZIP] ' : '📄 ' }}{{ $f['name'] }} ({{ $f['size_formatted'] }})
                            </option>
                        @endforeach
                    </select>
                </form>
            @endif
        </div>

        <div class="flex items-center gap-2 shrink-0">
            <!-- Form Upload Berkas Cepat (CSV, XLSX, ZIP) Langsung di Halaman Ini -->
            <form action="{{ route('dtsen.upload') }}" method="POST" enctype="multipart/form-data" class="inline-flex items-center" id="quickUploadForm" data-chunk-upload="{{ route('dtsen.upload.init') }}">
                @csrf
                <input type="hidden" name="source" value="data">
                <input type="file" name="dataset_file" id="quickFileInput" class="hidden" accept=".csv,.xlsx,.xls,.parquet,.pq,.json,.jsonl,.ndjson,.tsv,.txt,.dat,.ods,.dbf,.zip" onchange="if(this.files[0]) { this.form.requestSubmit(); }">
                <button type="button" 
                        onclick="document.getElementById('quickFileInput').click()" 
                        class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white font-extrabold text-xs rounded-xl shadow-xs transition-all flex items-center gap-1.5 cursor-pointer"
                        title="Unggah berkas CSV, Excel, Parquet, JSON, TSV, ODS, DBF, atau ZIP. Sistem akan otomatis melatih variabel baru & mengekstrak ZIP langsung!">
                    <i class="fi fi-rr-cloud-upload text-sm"></i>
                    <span>Unggah Berkas / Arsip (.ZIP)</span>
                </button>
            </form>

            <a href="{{ route('dtsen.files') }}" 
               class="px-2.5 py-1.5 bg-white hover:bg-slate-100 text-slate-700 font-bold text-xs rounded-xl border border-slate-200 shadow-2xs transition-all flex items-center gap-1"
               title="Buka Manajemen Berkas Lengkap di Folder src-dtsen/">
                <i class="fi fi-rr-folder"></i> <span>Folder src-dtsen</span>
            </a>
        </div>
    </div>

    <!-- Header Banner Modul -->
    <div class="p-4 sm:p-5 bg-white rounded-2xl border border-slate-200 shadow-xs flex flex-col lg:flex-row lg:items-center justify-between gap-3 sm:gap-4">
        <div class="flex flex-wrap items-center gap-2.5">
            <span class="p-2.5 rounded-xl bg-blue-50 text-blue-600 text-lg font-bold flex items-center justify-center shrink-0">
                <i class="{{ $activeDatasetScopeIcon ?? 'fi fi-rr-table' }}"></i>
            </span>
            <h2 class="text-xl font-extrabold text-slate-900 tracking-tight">
                Tabel Master Data Terpadu
            </h2>
            <span class="px-2.5 py-1 rounded-full text-xs font-bold border flex items-center gap-1 shrink-0 {{ $activeDatasetScopeBadge ?? 'bg-indigo-50 text-indigo-700 border-indigo-200' }}">
                <i class="{{ $activeDatasetScopeIcon ?? 'fi fi-rr-apps' }}"></i> {{ $activeDatasetScopeLabel ?? 'Set Terpadu (Keduanya)' }}
            </span>
            <span class="px-2.5 py-1 rounded-full bg-slate-100 text-slate-800 text-xs font-bold font-mono border border-slate-200 shrink-0">
                {{ number_format($records->total()) }} Baris
            </span>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0 justify-start lg:justify-end">
            <!-- Atur Kolom -->
            <button type="button" 
                    @click="showColumnModal = true" 
                    class="px-3.5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold text-xs rounded-xl border border-slate-300 shadow-xs transition-all flex items-center gap-2 cursor-pointer whitespace-nowrap">
                <i class="fi fi-rr-settings-sliders"></i> <span>Atur Kolom (<span x-text="visibleCols.length"></span>/{{ count($activeColumnsMap) }})</span>
            </button>
            
            <!-- Tombol Navigasi ke Halaman Ekspor Data -->
            <a href="{{ route('dtsen.export-page', request()->all()) }}" 
               class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-xs rounded-xl shadow-xs transition-all flex items-center gap-2 cursor-pointer whitespace-nowrap"
               title="Buka Pusat Ekspor Data DTSEN 2026 (Paket ZIP: CSV / Excel + Metadata)">
                <i class="fi fi-rr-download text-sm"></i> <span>Ekspor Data</span>
            </a>

            <!-- Reset Filter -->
            <a href="{{ route('dtsen.data') }}" 
               class="px-3.5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs rounded-xl border border-slate-300 shadow-xs transition-all flex items-center gap-1.5 cursor-pointer whitespace-nowrap">
                <i class="fi fi-rr-refresh"></i> <span>Reset Filter</span>
            </a>

            <!-- Kosongkan Data / Hapus Data yang Ditampilkan -->
            @if(($totalSystemRows ?? $totalRows) > 0)
                <button type="button" 
                        @click="showClearModal = true; window.dispatchEvent(new CustomEvent('open-clear-modal'))" 
                        class="px-3.5 py-2 bg-rose-50 hover:bg-rose-100 text-rose-700 font-extrabold text-xs rounded-xl border border-rose-300 shadow-xs transition-all flex items-center gap-1.5 cursor-pointer whitespace-nowrap"
                        title="Kosongkan seluruh dataset yang sedang aktif ditampilkan dari sistem">
                    <i class="fi fi-rr-trash"></i> <span>Kosongkan Data</span>
                </button>
            @endif
        </div>
    </div>

    @if(($totalSystemRows ?? $totalRows) === 0)
        <!-- Keadaan Kosong (Belum Ada Data) -->
        <div class="p-8 sm:p-12 bg-white rounded-2xl border-2 border-dashed border-slate-300 text-center space-y-5">
            <div class="w-16 h-16 bg-blue-50 text-blue-600 rounded-2xl flex items-center justify-center text-3xl mx-auto font-bold shadow-xs">
                <i class="fi fi-rr-folder-open"></i>
            </div>
            <div class="space-y-1.5 max-w-lg mx-auto">
                <h3 class="font-extrabold text-slate-900 text-lg">Belum Ada Dataset yang Dimuat ke Sistem</h3>
                <p class="text-xs text-slate-600 leading-relaxed">
                    Pilih berkas yang sudah ada di folder <code class="font-mono bg-slate-100 text-blue-700 px-1.5 py-0.5 rounded border border-slate-200">src-dtsen/</code> atau unggah langsung berkas dataset/arsip <strong>.ZIP</strong> baru di bawah. Sistem akan otomatis mengekstrak berkas, melatih kamus variabel, dan memuat tabel seketika!
                </p>
            </div>

            @if(!empty($srcDtsenFiles) && count($srcDtsenFiles) > 0)
                <div class="max-w-md mx-auto p-4 bg-slate-50 border border-slate-200 rounded-2xl space-y-3 text-left">
                    <label class="block text-xs font-black text-slate-800 uppercase tracking-wider">
                        <i class="fi fi-rr-database text-blue-600"></i> Pilih Berkas dari folder src-dtsen/ ({{ count($srcDtsenFiles) }} Berkas Tersedia):
                    </label>
                    <form action="{{ route('dtsen.import-local') }}" method="POST" class="space-y-2.5" @submit.prevent="window.paduApp.startLocalImportSubmit($event)">
                        @csrf
                        <select name="selected_file" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-white font-bold text-xs text-slate-800 outline-none focus:ring-2 focus:ring-blue-500 shadow-2xs">
                            @foreach($srcDtsenFiles as $f)
                                <option value="{{ $f['name'] }}">
                                    {{ $f['extension'] === 'zip' ? '📦 [ZIP] ' : '📄 ' }}{{ $f['name'] }} ({{ $f['size_formatted'] }})
                                </option>
                            @endforeach
                        </select>
                        <button type="submit" class="w-full py-2 bg-blue-600 hover:bg-blue-700 text-white font-extrabold text-xs rounded-xl shadow-xs transition-all flex items-center justify-center gap-2 cursor-pointer">
                            <i class="fi fi-rr-bolt"></i> <span>Muat Dataset Terpilih Langsung</span>
                        </button>
                    </form>
                </div>
            @endif

            <div class="pt-2 flex flex-wrap items-center justify-center gap-3">
                <button type="button" 
                        onclick="document.getElementById('quickFileInput').click()" 
                        class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-xs shadow-md transition-all inline-flex items-center gap-2 cursor-pointer">
                    <i class="fi fi-rr-cloud-upload"></i> <span>Unggah Berkas Baru (.CSV, .XLSX, .ZIP)</span>
                </button>
                <a href="{{ route('dtsen.files') }}" class="px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs border border-slate-300 shadow-xs transition-all inline-flex items-center gap-2 cursor-pointer">
                    <i class="fi fi-rr-folder"></i> <span>Buka Manajemen Berkas 1. DATA</span>
                </a>
            </div>
        </div>
    @else
        <!-- TABEL DATA MASTER CONTAINER -->
        <div class="p-6 bg-white rounded-2xl border border-slate-200 shadow-sm space-y-5" id="tabel-data">
            
            <!-- SEARCH ENGINE & FILTER BAR -->
            <form method="GET" action="{{ route('dtsen.data') }}#tabel-data" id="dataTableSearchForm" class="space-y-3.5">
                <!-- Baris 1: Search By, Input Pencarian, Tombol Cari, Bulk Search, Unduh CSV -->
                <div class="flex flex-col md:flex-row items-stretch md:items-center gap-2">
                    <!-- Search By Selector -->
                    <div class="shrink-0">
                        <select name="search_by" 
                                aria-label="Target Pencarian Kolom"
                                class="w-full md:w-auto px-3.5 py-2.5 bg-slate-100 hover:bg-slate-200/80 border border-slate-300 text-slate-900 font-black text-xs rounded-xl outline-none focus:ring-2 focus:ring-blue-500 cursor-pointer transition-all shadow-xs">
                            <option value="all" {{ ($searchBy ?? 'all') === 'all' ? 'selected' : '' }}>Semua Kolom</option>
                            <option value="nik" {{ ($searchBy ?? '') === 'nik' ? 'selected' : '' }}>NIK (Kependudukan)</option>
                            <option value="kk" {{ ($searchBy ?? '') === 'kk' ? 'selected' : '' }}>No. Kartu Keluarga (KK)</option>
                            <option value="nama" {{ ($searchBy ?? '') === 'nama' ? 'selected' : '' }}>Nama Lengkap</option>
                            <option value="wilayah" {{ ($searchBy ?? '') === 'wilayah' ? 'selected' : '' }}>Wilayah Domisili</option>
                            <option value="jenis_kelamin" {{ ($searchBy ?? '') === 'jenis_kelamin' ? 'selected' : '' }}>Jenis Kelamin</option>
                            <option value="status_kawin" {{ ($searchBy ?? '') === 'status_kawin' ? 'selected' : '' }}>Status Perkawinan</option>
                            <option value="status_bekerja" {{ ($searchBy ?? '') === 'status_bekerja' ? 'selected' : '' }}>Status Bekerja</option>
                        </select>
                    </div>

                    <!-- Search Input Field -->
                    <div class="relative flex-1 flex items-center">
                        <i class="fi fi-rr-search text-slate-400 text-sm pointer-events-none" 
                           style="position: absolute; left: 14px; top: 50%; transform: translateY(-50%); z-index: 5;"></i>
                        <input type="text" 
                               name="search" 
                               value="{{ $search }}" 
                               placeholder="Ketik kata kunci atau bahasa alami (misal: laki sma sudah menikah mobil, minimal 2 perempuan per kk)..." 
                               style="padding-left: 44px !important; padding-right: 80px !important;"
                               class="w-full pl-10 pr-20 py-2.5 bg-slate-50 border border-slate-300 text-slate-900 font-bold text-xs rounded-xl outline-none focus:ring-2 focus:ring-blue-500 focus:bg-white transition-all shadow-xs">
                        @if(!empty($search))
                            <a href="{{ route('dtsen.data', array_merge(request()->except('search'), ['page' => 1])) }}#tabel-data" 
                               class="text-slate-400 hover:text-slate-700 font-extrabold text-xs flex items-center gap-1"
                               style="position: absolute; right: 14px; top: 50%; transform: translateY(-50%); z-index: 5;">
                                <i class="fi fi-rr-cross-small text-sm"></i> <span>Clear</span>
                            </a>
                        @endif
                    </div>

                    <!-- Action Buttons -->
                    <div class="flex items-center gap-2 shrink-0">
                        <button type="submit" class="flex-1 md:flex-initial px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-black text-xs rounded-xl shadow-xs transition-all flex items-center justify-center gap-1.5 cursor-pointer whitespace-nowrap">
                            <i class="fi fi-rr-search"></i> <span>Cari Data</span>
                        </button>

                        <button type="button" 
                                @click="showBulkSearchModal = true" 
                                class="flex-1 md:flex-initial px-4 py-2.5 rounded-xl border font-black text-xs flex items-center justify-center gap-1.5 transition-all shadow-xs cursor-pointer whitespace-nowrap {{ !empty($bulkSearch) ? 'bg-indigo-600 text-white border-indigo-700 shadow-md shadow-indigo-600/20' : 'bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border-indigo-200' }}">
                            <i class="fi fi-rr-users-alt"></i> <span>Bulk Search</span>
                            @if(!empty($bulkSearch))
                                <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                            @endif
                        </button>
                    </div>
                </div>

                <!-- Hidden inputs to retain current bulk search and column filters when submitting normal form -->
                @if(!empty($bulkSearch))
                    <input type="hidden" name="bulk_search" value="{{ $bulkSearch }}">
                    <input type="hidden" name="bulk_field" value="{{ $bulkField ?? 'nik' }}">
                @endif

                @foreach(request()->query() as $qk => $qv)
                    @if(!in_array($qk, ['page', 'search', 'search_by', 'bulk_search', 'bulk_field', 'desil', 'quality_status', 'order_by', 'per_page', '_token']) && !empty($qv))
                        <input type="hidden" name="{{ $qk }}" value="{{ is_array($qv) ? implode(',', $qv) : $qv }}">
                    @endif
                @endforeach

                <!-- Baris 2: Filter Cepat, Urutkan (Flexible Sorts), & Set Row Numbers -->
                <div class="flex flex-wrap items-center justify-between gap-3 pt-3.5 mt-1 border-t border-slate-200/80 text-xs">
                    <div class="flex flex-wrap items-center gap-2 sm:gap-2.5">
                        <span class="font-black text-slate-500 text-[11px] uppercase tracking-wider">Filter Cepat:</span>
                        
                        <!-- Desil Filter -->
                        <select id="filter_desil" name="desil" onchange="document.getElementById('dataTableSearchForm').submit()" aria-label="Filter Berdasarkan Desil" class="px-3 py-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 font-bold text-xs cursor-pointer outline-none focus:ring-2 focus:ring-blue-500 shadow-2xs transition-all">
                            <option value="semua" {{ $desil === 'semua' ? 'selected' : '' }}>Semua Desil</option>
                            @for($d = 1; $d <= 10; $d++)
                                <option value="{{ $d }}" {{ (string)$desil === (string)$d ? 'selected' : '' }}>Desil {{ $d }}</option>
                            @endfor
                        </select>

                        <!-- QC Status Filter -->
                        <select id="filter_quality_status" name="quality_status" onchange="document.getElementById('dataTableSearchForm').submit()" aria-label="Filter Berdasarkan Status Quality Check" class="px-3 py-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 font-bold text-xs cursor-pointer outline-none focus:ring-2 focus:ring-blue-500 shadow-2xs transition-all">
                            <option value="semua" {{ $qualityStatus === 'semua' ? 'selected' : '' }}>Semua Status QC</option>
                            <option value="Valid" {{ $qualityStatus === 'Valid' ? 'selected' : '' }}>Hanya Valid</option>
                            <option value="Warning" {{ $qualityStatus === 'Warning' ? 'selected' : '' }}>Hanya Warning</option>
                            <option value="Critical" {{ $qualityStatus === 'Critical' ? 'selected' : '' }}>Hanya Critical</option>
                        </select>

                        <!-- Flexible Sorts Selector -->
                        <div class="flex items-center gap-2 pl-2 sm:pl-3 sm:border-l border-slate-200">
                            <span class="inline-flex items-center gap-1 font-black text-slate-500 text-[11px] uppercase tracking-wider whitespace-nowrap">
                                <i class="fi fi-rr-sort-alt text-xs"></i> <span>Urutkan:</span>
                            </span>
                            <select name="order_by" onchange="document.getElementById('dataTableSearchForm').submit()" aria-label="Urutkan Data" class="px-3 py-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 font-bold text-xs cursor-pointer outline-none focus:ring-2 focus:ring-blue-500 shadow-2xs transition-all">
                                <option value="id_desc" {{ ($orderBy ?? '') === 'id_desc' ? 'selected' : '' }}>ID / Input Terbaru</option>
                                <option value="id_asc" {{ ($orderBy ?? '') === 'id_asc' ? 'selected' : '' }}>ID / Input Terlama</option>
                                <option value="kk_asc" {{ ($orderBy ?? '') === 'kk_asc' ? 'selected' : '' }}>Nomor KK Sama (Per KK)</option>
                                <option value="nik_asc" {{ ($orderBy ?? '') === 'nik_asc' ? 'selected' : '' }}>NIK (0 - 9)</option>
                                <option value="nik_desc" {{ ($orderBy ?? '') === 'nik_desc' ? 'selected' : '' }}>NIK (9 - 0)</option>
                                <option value="nama_asc" {{ ($orderBy ?? '') === 'nama_asc' ? 'selected' : '' }}>Nama (A - Z)</option>
                                <option value="nama_desc" {{ ($orderBy ?? '') === 'nama_desc' ? 'selected' : '' }}>Nama (Z - A)</option>
                                <option value="gaji_desc" {{ ($orderBy ?? '') === 'gaji_desc' ? 'selected' : '' }}>Gaji Tertinggi</option>
                                <option value="gaji_asc" {{ ($orderBy ?? '') === 'gaji_asc' ? 'selected' : '' }}>Gaji Terendah</option>
                                <option value="tgl_asc" {{ ($orderBy ?? '') === 'tgl_asc' ? 'selected' : '' }}>Tanggal Lahir (Tertua)</option>
                                <option value="tgl_desc" {{ ($orderBy ?? '') === 'tgl_desc' ? 'selected' : '' }}>Tanggal Lahir (Termuda)</option>
                                <option value="desil_asc" {{ ($orderBy ?? '') === 'desil_asc' ? 'selected' : '' }}>Desil Terendah (1 - 10)</option>
                                <option value="desil_desc" {{ ($orderBy ?? '') === 'desil_desc' ? 'selected' : '' }}>Desil Tertinggi (10 - 1)</option>
                            </select>
                        </div>
                    </div>

                    <!-- Set Row Numbers (Baris Per Halaman) -->
                    <div class="flex items-center gap-1.5">
                        <span class="inline-flex items-center gap-1 font-black text-slate-500 text-[11px] uppercase tracking-wider whitespace-nowrap">
                            <i class="fi fi-rr-list text-xs"></i> <span>Baris:</span>
                        </span>
                        <select name="per_page" onchange="document.getElementById('dataTableSearchForm').submit()" aria-label="Jumlah Baris Per Halaman" class="px-3 py-1.5 rounded-xl border border-slate-300 bg-white hover:bg-slate-50 text-slate-800 font-bold text-xs cursor-pointer outline-none focus:ring-2 focus:ring-blue-500 shadow-2xs transition-all">
                            <option value="10" {{ ($perPage ?? 15) == 10 ? 'selected' : '' }}>10 baris</option>
                            <option value="15" {{ ($perPage ?? 15) == 15 ? 'selected' : '' }}>15 baris</option>
                            <option value="25" {{ ($perPage ?? 15) == 25 ? 'selected' : '' }}>25 baris</option>
                            <option value="50" {{ ($perPage ?? 15) == 50 ? 'selected' : '' }}>50 baris</option>
                            <option value="100" {{ ($perPage ?? 15) == 100 ? 'selected' : '' }}>100 baris</option>
                            <option value="250" {{ ($perPage ?? 15) == 250 ? 'selected' : '' }}>250 baris</option>
                            <option value="500" {{ ($perPage ?? 15) == 500 ? 'selected' : '' }}>500 baris</option>
                        </select>
                    </div>
                </div>
            </form>

            <!-- BULK SEARCH ACTIVE STATUS BANNER -->
            @if(!empty($bulkSearch))
                @php
                    $bulkItems = array_filter(preg_split('/[\r\n,;\s]+/', trim($bulkSearch)));
                    $bulkItemCount = count($bulkItems);
                @endphp
                <div class="flex items-center justify-between gap-3 p-3 bg-indigo-50 border border-indigo-200 rounded-xl text-xs font-bold text-indigo-900 shadow-xs">
                    <div class="flex items-center gap-2">
                        <span class="w-6 h-6 rounded-lg bg-indigo-600 text-white flex items-center justify-center text-xs shrink-0"><i class="fi fi-rr-users-alt"></i></span>
                        <span>Bulk Search Aktif: Menyaring <strong>{{ number_format($bulkItemCount) }}</strong> nilai <strong>{{ strtoupper($bulkField ?? 'nik') }}</strong> spesifik.</span>
                    </div>
                    <button type="button" @click="clearBulkSearch()" class="px-2.5 py-1 rounded-lg bg-indigo-200 hover:bg-indigo-300 text-indigo-900 text-xs font-black cursor-pointer inline-flex items-center gap-1 transition-all">
                        <i class="fi fi-rr-cross-small"></i> <span>Hapus Bulk Search</span>
                    </button>
                </div>
            @endif

            <!-- COUNT RESULT & FILTER STATUS BANNER -->
            @php
                $hasCustomColFilters = false;
                foreach(request()->query() as $qk => $qv) {
                    if (!in_array($qk, ['page', 'search', 'search_by', 'bulk_search', 'bulk_field', 'desil', 'quality_status', 'order_by', 'per_page', '_token']) && !empty($qv) && $qv !== 'semua') {
                        $hasCustomColFilters = true;
                        break;
                    }
                }
                $isFiltered = !empty($search) || !empty($bulkSearch) || $desil !== 'semua' || $qualityStatus !== 'semua' || $hasCustomColFilters;
            @endphp
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 p-3.5 rounded-xl bg-slate-50 border border-slate-200">
                <div class="flex items-center gap-2.5">
                    <span class="w-8 h-8 rounded-lg {{ $isFiltered ? 'bg-blue-600 text-white' : 'bg-slate-200 text-slate-700' }} flex items-center justify-center font-black text-sm shrink-0">
                        <i class="fi fi-rr-stats"></i>
                    </span>
                    <div class="text-xs text-slate-700 flex flex-wrap items-center gap-1.5">
                        <span>Ditemukan <strong class="text-blue-700 text-sm font-black">{{ number_format($records->total()) }}</strong> data</span>
                        @if(isset($totalKk) && $totalKk > 0 && $totalKk < $records->total())
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-indigo-50 text-indigo-700 border border-indigo-200 font-extrabold text-[11px] shadow-2xs" title="Jumlah Nomor Kartu Keluarga (KK) unik tanpa perulangan anggota keluarga">
                                <i class="fi fi-rr-users-alt text-xs"></i> <span>{{ number_format($totalKk) }} KK Unik</span>
                            </span>
                        @endif
                        <span class="text-slate-500 font-normal"> (Menampilkan baris <strong>{{ number_format($records->firstItem() ?: 0) }}</strong> &ndash; <strong>{{ number_format($records->lastItem() ?: 0) }}</strong>)</span>
                        <span class="text-slate-400 font-normal"> dari total <strong>{{ number_format($totalSystemRows ?? $totalRows) }}</strong> data terdaftar di sistem.</span>
                    </div>
                </div>

                @if($isFiltered)
                    <div class="flex items-center gap-2 shrink-0">
                        <span class="px-2.5 py-1 rounded-full text-[10px] font-black uppercase tracking-wider bg-blue-100 text-blue-800 border border-blue-200 flex items-center gap-1">
                            <i class="fi fi-rr-filter"></i> Terfilter
                        </span>
                        <a href="{{ route('dtsen.data') }}#tabel-data" class="px-3 py-1 rounded-lg bg-rose-50 text-rose-700 border border-rose-200 font-black text-xs hover:bg-rose-100 transition-colors flex items-center gap-1 shadow-2xs">
                            <i class="fi fi-rr-cross-small"></i> <span>Reset Semua Filter</span>
                        </a>
                    </div>
                @endif
            </div>

            @if(!empty($aggregateInsight))
                <div class="p-3.5 bg-slate-50 border border-slate-200/90 rounded-2xl flex flex-wrap items-center justify-between gap-3 shadow-2xs">
                    <div class="flex flex-wrap items-center gap-2.5">
                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-xl bg-slate-900 text-white font-extrabold text-xs shadow-2xs">
                            <i class="fi fi-rr-chart-pie-alt"></i> <span>Mode Analisis Wilayah</span>
                        </span>
                        <span class="text-xs text-slate-700 font-bold">
                            Variabel: <span class="text-blue-700 font-extrabold">{{ $aggregateInsight['clean_target_label'] }}</span>
                        </span>
                        <span class="text-slate-300">&bull;</span>
                        <span class="text-xs text-slate-600">
                            Dimensi: <strong>{{ $aggregateInsight['dimension_label'] }}</strong>
                        </span>
                        <span class="px-2 py-0.5 rounded-lg text-[11px] font-bold bg-blue-50 text-blue-800 border border-blue-200">
                            Fokus Kolom Aktif ({{ count($aggregateInsight['focus_columns']) }} Kolom Relevan)
                        </span>
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        <button type="button" @click="resetCols()" class="px-2.5 py-1 bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 rounded-xl text-xs font-bold transition-all shadow-2xs flex items-center gap-1 cursor-pointer" title="Buka dan tampilkan seluruh 200+ kolom tabel">
                            <i class="fi fi-rr-expand"></i> <span>Buka Semua Kolom</span>
                        </button>
                        <a href="{{ route('dtsen.data', array_merge(request()->except('search'), ['page' => 1])) }}#tabel-data" 
                           class="px-2.5 py-1 bg-white hover:bg-rose-50 text-rose-600 hover:text-rose-700 border border-rose-200 rounded-xl text-xs font-bold transition-all shadow-2xs flex items-center gap-1 cursor-pointer">
                            <i class="fi fi-rr-cross-small"></i> <span>Hapus Analisis</span>
                        </a>
                    </div>
                </div>
            @elseif(!empty($nlqInfo) && !empty($nlqInfo['is_nlq']) && !empty($nlqInfo['tags']))
                <div class="p-3.5 bg-gradient-to-r from-blue-50/90 via-indigo-50/80 to-purple-50/90 border border-indigo-200/90 rounded-2xl flex flex-wrap items-center justify-between gap-3 shadow-xs">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 text-white font-black text-xs shadow-xs">
                            <i class="fi fi-rr-sparkles"></i> <span>Pencarian Cerdas Alami</span>
                        </span>
                        <span class="text-xs text-slate-600 font-semibold hidden sm:inline">Kriteria terdeteksi:</span>
                        @foreach($nlqInfo['tags'] as $tag)
                            @php
                                $isMissingCol = str_contains($tag, '(Kolom N/A)');
                                $displayTag = str_replace(' (Kolom N/A)', '', $tag);
                            @endphp
                            @if($isMissingCol)
                                <span class="px-2.5 py-1 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 font-bold text-xs shadow-2xs flex items-center gap-1.5" title="Kriteria ini dikenali namun kolomnya belum ada di dataset aktif ini">
                                    <i class="fi fi-rr-info text-amber-600 text-[10px]"></i> {{ $displayTag }} <span class="text-[9px] bg-amber-200/80 text-amber-900 px-1 py-0.5 rounded font-semibold uppercase tracking-wider">Kolom N/A</span>
                                </span>
                            @else
                                <span class="px-2.5 py-1 rounded-xl bg-white border border-indigo-200 text-indigo-900 font-extrabold text-xs shadow-2xs flex items-center gap-1.5">
                                    <i class="fi fi-rr-check text-emerald-600 text-[10px]"></i> {{ $tag }}
                                </span>
                            @endif
                        @endforeach
                    </div>
                    <a href="{{ route('dtsen.data', array_merge(request()->except('search'), ['page' => 1])) }}#tabel-data" 
                       class="px-3 py-1 bg-white hover:bg-rose-50 text-rose-600 hover:text-rose-700 border border-rose-200 rounded-xl text-xs font-bold transition-all shadow-2xs flex items-center gap-1 cursor-pointer">
                        <i class="fi fi-rr-cross-small"></i> <span>Hapus Filter Alami</span>
                    </a>
                </div>
            @endif

            <!-- MODAL BULK SEARCH BY NIK & KK -->
            <div x-show="showBulkSearchModal" 
                 x-cloak 
                 @keydown.escape.window="showBulkSearchModal = false"
                 class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/60 backdrop-blur-xs p-3 sm:p-6 flex items-center justify-center"
                 style="display: none;">
                <div @click.away="showBulkSearchModal = false" class="bg-white rounded-2xl max-w-xl w-full p-5 sm:p-6 space-y-4 shadow-2xl border border-slate-200 my-auto flex flex-col">
                    <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                        <div class="flex items-center gap-2.5">
                            <span class="w-9 h-9 rounded-xl bg-indigo-100 text-indigo-700 flex items-center justify-center text-sm font-black shrink-0">
                                <i class="fi fi-rr-users-alt"></i>
                            </span>
                            <h3 class="font-extrabold text-slate-900 text-sm">Bulk Search (Pencarian Massal NIK / KK)</h3>
                        </div>
                        <button type="button" @click="showBulkSearchModal = false" class="text-slate-400 hover:text-slate-600 text-base cursor-pointer">
                            <i class="fi fi-rr-cross"></i>
                        </button>
                    </div>

                    <form method="GET" action="{{ route('dtsen.data') }}#tabel-data" class="space-y-4">
                        <!-- Target Field Radio -->
                        <div class="space-y-1.5">
                            <label class="block text-xs font-black text-slate-700 uppercase tracking-wider">Pilih Target Identitas:</label>
                            <div class="grid grid-cols-2 gap-2">
                                <label class="flex items-center gap-2 p-3 rounded-xl border cursor-pointer transition-all" 
                                       :class="bulkSearchField === 'nik' ? 'bg-indigo-50 border-indigo-500 text-indigo-900 font-black ring-2 ring-indigo-500/30' : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100'">
                                    <input type="radio" name="bulk_field" value="nik" x-model="bulkSearchField" class="accent-indigo-600">
                                    <span class="text-xs">NIK (Kependudukan)</span>
                                </label>
                                <label class="flex items-center gap-2 p-3 rounded-xl border cursor-pointer transition-all" 
                                       :class="bulkSearchField === 'kk' ? 'bg-indigo-50 border-indigo-500 text-indigo-900 font-black ring-2 ring-indigo-500/30' : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100'">
                                    <input type="radio" name="bulk_field" value="kk" x-model="bulkSearchField" class="accent-indigo-600">
                                    <span class="text-xs">Nomor Kartu Keluarga (KK)</span>
                                </label>
                            </div>
                        </div>

                        <!-- Textarea -->
                        <div class="space-y-1.5">
                            <div class="flex items-center justify-between text-xs">
                                <label for="bulkSearchTextarea" class="font-black text-slate-700 uppercase tracking-wider">Daftar Nomor Identitas:</label>
                                <span class="text-[11px] font-mono font-bold text-indigo-600" x-text="bulkSearchCount + ' nomor terdeteksi'"></span>
                            </div>
                            <textarea id="bulkSearchTextarea" 
                                      name="bulk_search" 
                                      x-model="bulkSearchInput"
                                      rows="7" 
                                      placeholder="Tempelkan daftar NIK atau No. KK di sini...&#10;Contoh:&#10;3201012010187820&#10;3201012010187819&#10;3201012010187818&#10;(Bisa dipisahkan baris baru, koma, titik koma, atau spasi)"
                                      class="w-full p-3 font-mono text-xs bg-slate-50 border border-slate-300 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500 focus:bg-white transition-all"></textarea>
                        </div>

                        <!-- Retain other params -->
                        @if(!empty($search))
                            <input type="hidden" name="search" value="{{ $search }}">
                        @endif
                        @if(!empty($searchBy))
                            <input type="hidden" name="search_by" value="{{ $searchBy }}">
                        @endif
                        @if(!empty($perPage))
                            <input type="hidden" name="per_page" value="{{ $perPage }}">
                        @endif
                        @if(!empty($orderBy))
                            <input type="hidden" name="order_by" value="{{ $orderBy }}">
                        @endif

                        <div class="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                            <button type="button" @click="showBulkSearchModal = false" class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs cursor-pointer">
                                Batal
                            </button>
                            <button type="submit" class="px-5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-black text-xs shadow-md transition-all flex items-center gap-1.5 cursor-pointer">
                                <i class="fi fi-rr-check"></i> <span>Terapkan Bulk Search</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- MODAL POPUP ATUR KOLOM TABEL (58 VARIABEL) -->
            <div x-show="showColumnModal" 
                 x-cloak 
                 @keydown.escape.window="showColumnModal = false"
                 class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/60 backdrop-blur-xs p-3 sm:p-6 flex items-center justify-center"
                 style="display: none;">
                <div @click.away="showColumnModal = false" class="bg-white rounded-2xl max-w-4xl w-full p-5 sm:p-6 space-y-4 shadow-2xl border border-slate-200 my-auto flex flex-col max-h-[88vh]">
                    <div class="flex items-center justify-between border-b border-slate-100 pb-3 shrink-0">
                        <h3 class="font-extrabold text-slate-900 text-sm flex items-center gap-2">
                            <i class="fi fi-rr-settings-sliders"></i> <span>Pengatur Tampilan Kolom Tabel ({{ count($activeColumnsMap) }} Variabel Terdeteksi)</span>
                        </h3>
                        <button type="button" @click="showColumnModal = false" class="text-slate-400 hover:text-slate-700 font-extrabold text-lg p-1 cursor-pointer">&times;</button>
                    </div>

                    <!-- Dropdown Filter Kategori & Quick Toolbar (Anti-Scroll Down) -->
                    <div class="p-3 bg-slate-50 rounded-xl border border-slate-200/90 flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-2.5 shrink-0">
                        <div class="flex items-center gap-2 flex-1 min-w-0">
                            <label for="podesBlockSelect" class="text-xs font-black text-slate-700 whitespace-nowrap flex items-center gap-1.5 shrink-0">
                                <i class="fi fi-rr-filter text-blue-600"></i> Pilih Dropdown Kategori:
                            </label>
                            <select id="podesBlockSelect" 
                                    x-model="selectedBlockFilter" 
                                    class="w-full sm:w-auto flex-1 px-3 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-bold text-slate-800 outline-none focus:ring-2 focus:ring-blue-500 shadow-2xs cursor-pointer truncate">
                                <option value="all">-- Semua Kategori / Blok ({{ count($activeColumnsMap) }} Kolom) --</option>
                                @if($isPodesDataset ?? false)
                                    @foreach($podesCategoryGroups as $gKey => $gData)
                                        @if(!empty($gData['cols']) && count($gData['cols']) > 0)
                                            <option value="{{ $gKey }}">{{ $gData['title'] }} ({{ count($gData['cols']) }} Kolom)</option>
                                        @endif
                                    @endforeach
                                @else
                                    <option value="individu">Set Data Anggota Keluarga / Individu ({{ count($activeIndividuCols ?? []) }} Kolom)</option>
                                    <option value="keluarga">Set Data Keluarga / Rumah Tangga ({{ count($activeKeluargaCols ?? []) }} Kolom)</option>
                                    @if(!empty($activeExtraCols) && count($activeExtraCols) > 0)
                                        <option value="extra">Variabel Tambahan / Survei ({{ count($activeExtraCols) }} Kolom)</option>
                                    @endif
                                @endif
                            </select>
                        </div>

                        <!-- Quick Search & Toggle Actions -->
                        <div class="flex items-center gap-2 shrink-0">
                            <div class="relative w-44 sm:w-56">
                                <i class="fi fi-rr-search text-slate-400 text-xs pointer-events-none" style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%);"></i>
                                <input type="text" 
                                       x-model="colModalSearch" 
                                       placeholder="Cari nama kolom..." 
                                       style="padding-left: 28px !important; padding-right: 24px !important;" 
                                       class="w-full py-1.5 text-xs bg-white border border-slate-300 rounded-lg outline-none focus:ring-2 focus:ring-blue-500 font-medium">
                                <button type="button" 
                                        x-show="colModalSearch" 
                                        @click="colModalSearch = ''" 
                                        class="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 text-xs font-bold cursor-pointer">&times;</button>
                            </div>

                            <button type="button" 
                                    @click="allBlocksExpanded ? collapseAllBlocks() : expandAllBlocks()" 
                                    class="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-100 text-slate-700 text-xs font-bold transition-colors flex items-center gap-1 cursor-pointer whitespace-nowrap shadow-2xs">
                                <i class="fi fi-rr-expand text-blue-600" :class="allBlocksExpanded ? 'rotate-180' : ''"></i>
                                <span x-text="allBlocksExpanded ? 'Tutup Semua' : 'Buka Semua'"></span>
                            </button>

                            <button type="button" 
                                    @click="deselectAllCols()" 
                                    class="px-2.5 py-1.5 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-bold transition-colors flex items-center gap-1 cursor-pointer whitespace-nowrap shadow-2xs"
                                    title="Sembunyikan / kosongkan seluruh pilihan variabel tabel">
                                <i class="fi fi-rr-cross-circle text-rose-600"></i>
                                <span>Hapus Semua Variabel</span>
                            </button>
                        </div>
                    </div>

                    <div class="space-y-3 overflow-y-auto pr-2 flex-1 scrollbar-thin max-h-[60vh]">
                        @if($isPodesDataset ?? false)
                            <!-- PODES CATEGORY GROUPS (Resmi BPS Potensi Desa 2021) DENGAN DROPDOWN ACCORDION -->
                            @php
                                $groupColors = [
                                    'wilayah' => ['bg' => 'bg-teal-50/70', 'border' => 'border-teal-200', 'text' => 'text-teal-900', 'badge' => 'bg-teal-100 text-teal-800', 'check' => 'text-teal-600 focus:ring-teal-500'],
                                    'pemerintahan' => ['bg' => 'bg-blue-50/70', 'border' => 'border-blue-200', 'text' => 'text-blue-900', 'badge' => 'bg-blue-100 text-blue-800', 'check' => 'text-blue-600 focus:ring-blue-500'],
                                    'sosial_agama' => ['bg' => 'bg-emerald-50/70', 'border' => 'border-emerald-200', 'text' => 'text-emerald-900', 'badge' => 'bg-emerald-100 text-emerald-800', 'check' => 'text-emerald-600 focus:ring-emerald-500'],
                                    'infrastruktur' => ['bg' => 'bg-indigo-50/70', 'border' => 'border-indigo-200', 'text' => 'text-indigo-900', 'badge' => 'bg-indigo-100 text-indigo-800', 'check' => 'text-indigo-600 focus:ring-indigo-500'],
                                    'bencana_ekonomi' => ['bg' => 'bg-amber-50/70', 'border' => 'border-amber-200', 'text' => 'text-amber-900', 'badge' => 'bg-amber-100 text-amber-800', 'check' => 'text-amber-600 focus:ring-amber-500'],
                                    'lainnya' => ['bg' => 'bg-purple-50/70', 'border' => 'border-purple-200', 'text' => 'text-purple-900', 'badge' => 'bg-purple-100 text-purple-800', 'check' => 'text-purple-600 focus:ring-purple-500'],
                                ];
                            @endphp

                            @foreach($podesCategoryGroups as $gKey => $gData)
                                @if(!empty($gData['cols']) && count($gData['cols']) > 0)
                                    @php
                                        $colorName = $gData['color_key'] ?? $gKey;
                                        $cStyle = $groupColors[$colorName] ?? $groupColors['lainnya'];
                                        $colKeysJson = json_encode(array_keys($gData['cols']));
                                        $isFirstBlock = ($loop->first);
                                    @endphp
                                    <div x-show="selectedBlockFilter === 'all' || selectedBlockFilter === '{{ $gKey }}'"
                                         class="rounded-xl border {{ $cStyle['border'] }} overflow-hidden transition-all shadow-2xs">
                                        
                                        <!-- Clickable Dropdown Accordion Header -->
                                        <div @click="toggleBlock('{{ $gKey }}', {{ $isFirstBlock ? 'true' : 'false' }})" 
                                             class="p-3 {{ $cStyle['bg'] }} flex items-center justify-between cursor-pointer select-none hover:brightness-95 transition-all">
                                            <div class="flex items-center gap-2 min-w-0">
                                                <span class="w-6 h-6 rounded-lg bg-white/80 flex items-center justify-center text-xs {{ $cStyle['text'] }} shadow-2xs shrink-0">
                                                    <i class="{{ $gData['icon'] ?? 'fi fi-rr-folder' }}"></i>
                                                </span>
                                                <h4 class="text-xs font-black uppercase {{ $cStyle['text'] }} truncate">
                                                    {{ $gData['title'] }}
                                                </h4>
                                                <span class="px-2 py-0.5 rounded text-[10px] font-mono {{ $cStyle['badge'] }} font-bold shrink-0">
                                                    {{ count($gData['cols']) }} Kolom
                                                </span>
                                            </div>

                                            <div class="flex items-center gap-2 shrink-0">
                                                <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-white text-slate-700 shadow-2xs border border-slate-200"
                                                      x-text="visibleCountInBlock({{ $colKeysJson }}) + ' / {{ count($gData['cols']) }} Aktif'">
                                                </span>

                                                <div class="w-6 h-6 rounded-lg bg-white/80 flex items-center justify-center text-slate-600 transition-transform duration-200"
                                                     :class="isBlockExpanded('{{ $gKey }}', {{ $isFirstBlock ? 'true' : 'false' }}) ? 'rotate-180' : ''">
                                                    <i class="fi fi-rr-angle-small-down text-sm"></i>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Collapsible Dropdown Body -->
                                        <div x-show="isBlockExpanded('{{ $gKey }}', {{ $isFirstBlock ? 'true' : 'false' }})" 
                                             x-cloak
                                             class="p-3 bg-white space-y-2 border-t {{ $cStyle['border'] }}">
                                            <!-- Quick Actions per Block -->
                                            <div class="flex items-center justify-between pb-1.5 border-b border-slate-100 text-[11px]">
                                                <span class="text-slate-500 font-medium">Klik kotak untuk menampilkan atau menyembunyikan kolom:</span>
                                                <div class="flex items-center gap-2">
                                                    <button type="button" @click.stop="selectAllInBlock({{ $colKeysJson }})" class="px-2.5 py-0.5 rounded bg-blue-50 text-blue-700 hover:bg-blue-100 font-bold transition-colors cursor-pointer text-[10px]">
                                                        <i class="fi fi-rr-check"></i> Pilih Semua ({{ count($gData['cols']) }})
                                                    </button>
                                                    <button type="button" @click.stop="deselectAllInBlock({{ $colKeysJson }})" class="px-2.5 py-0.5 rounded bg-slate-100 text-slate-600 hover:bg-slate-200 font-bold transition-colors cursor-pointer text-[10px]">
                                                        <i class="fi fi-rr-cross-small"></i> Kosongkan Blok
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- Checkbox Grid -->
                                            <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
                                                @foreach($gData['cols'] as $cKey => $cTitle)
                                                    @php
                                                        $searchLower = strtolower($cTitle . ' ' . $cKey);
                                                    @endphp
                                                    <label x-show="!colModalSearch || '{{ addslashes($searchLower) }}'.includes(colModalSearch.toLowerCase())"
                                                           class="flex items-center gap-2 p-2 rounded-lg border border-slate-200 bg-slate-50/50 hover:bg-white hover:border-blue-300 cursor-pointer text-xs font-bold text-slate-800 transition-all shadow-2xs">
                                                        <input type="checkbox" id="toggle_col_{{ $cKey }}" name="toggle_col_{{ $cKey }}" aria-label="Tampilkan kolom {{ $cTitle }}" :checked="isColVisible('{{ $cKey }}')" @change="toggleCol('{{ $cKey }}')" class="w-4 h-4 {{ $cStyle['check'] }} rounded border-slate-300">
                                                        <span class="truncate" title="{{ $cTitle }}">{{ $cTitle }}</span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>
                                @endif
                            @endforeach
                        @else
                            <!-- Group 1: Set Data Anggota Keluarga (Individu) dengan Dropdown Accordion -->
                            <div x-show="selectedBlockFilter === 'all' || selectedBlockFilter === 'individu'"
                                 class="rounded-xl border border-blue-200 overflow-hidden transition-all shadow-2xs">
                                <div @click="toggleBlock('individu', true)" 
                                     class="p-3 bg-blue-50/60 flex items-center justify-between cursor-pointer select-none hover:brightness-95 transition-all">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <span class="w-6 h-6 rounded-lg bg-white/80 flex items-center justify-center text-xs text-blue-900 shadow-2xs shrink-0">
                                            <i class="fi fi-rr-user"></i>
                                        </span>
                                        <h4 class="text-xs font-black uppercase text-blue-900 truncate">
                                            Set Data Anggota Keluarga / Individu
                                        </h4>
                                        <span class="px-2 py-0.5 rounded text-[10px] font-mono bg-blue-100 text-blue-800 font-bold shrink-0">
                                            {{ count($activeIndividuCols ?? []) }} Kolom
                                        </span>
                                    </div>

                                    <div class="flex items-center gap-2 shrink-0">
                                        <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-white text-slate-700 shadow-2xs border border-slate-200"
                                              x-text="visibleCountInBlock({{ json_encode(array_keys($activeIndividuCols ?? [])) }}) + ' / {{ count($activeIndividuCols ?? []) }} Aktif'">
                                        </span>

                                        <div class="w-6 h-6 rounded-lg bg-white/80 flex items-center justify-center text-slate-600 transition-transform duration-200"
                                             :class="isBlockExpanded('individu', true) ? 'rotate-180' : ''">
                                            <i class="fi fi-rr-angle-small-down text-sm"></i>
                                        </div>
                                    </div>
                                </div>

                                <div x-show="isBlockExpanded('individu', true)" x-cloak class="p-3 bg-white space-y-2 border-t border-blue-200">
                                    @if(!empty($activeIndividuCols) && count($activeIndividuCols) > 0)
                                        <div class="flex items-center justify-between pb-1.5 border-b border-slate-100 text-[11px]">
                                            <span class="text-slate-500 font-medium">Klik kotak untuk menampilkan atau menyembunyikan kolom:</span>
                                            <div class="flex items-center gap-2">
                                                <button type="button" @click.stop="selectAllInBlock({{ json_encode(array_keys($activeIndividuCols)) }})" class="px-2.5 py-0.5 rounded bg-blue-50 text-blue-700 hover:bg-blue-100 font-bold transition-colors cursor-pointer text-[10px]">
                                                    <i class="fi fi-rr-check"></i> Pilih Semua ({{ count($activeIndividuCols) }})
                                                </button>
                                                <button type="button" @click.stop="deselectAllInBlock({{ json_encode(array_keys($activeIndividuCols)) }})" class="px-2.5 py-0.5 rounded bg-slate-100 text-slate-600 hover:bg-slate-200 font-bold transition-colors cursor-pointer text-[10px]">
                                                    <i class="fi fi-rr-cross-small"></i> Kosongkan
                                                </button>
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
                                            @foreach($activeIndividuCols as $cKey => $cTitle)
                                                @php
                                                    $searchLower = strtolower($cTitle . ' ' . $cKey);
                                                @endphp
                                                <label x-show="!colModalSearch || '{{ addslashes($searchLower) }}'.includes(colModalSearch.toLowerCase())"
                                                       class="flex items-center gap-2 p-2 rounded-lg border border-slate-200 bg-white hover:bg-blue-100/60 cursor-pointer text-xs font-bold text-slate-800 transition-colors shadow-2xs">
                                                    <input type="checkbox" id="toggle_col_{{ $cKey }}" name="toggle_col_{{ $cKey }}" aria-label="Tampilkan kolom {{ $cTitle }}" :checked="isColVisible('{{ $cKey }}')" @change="toggleCol('{{ $cKey }}')" class="w-4 h-4 text-blue-600 rounded border-slate-300 focus:ring-blue-500">
                                                    <span class="truncate" title="{{ $cTitle }}">{{ $cTitle }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    @else
                                        <div class="p-3 bg-slate-50 rounded-lg border border-dashed border-blue-200 text-slate-500 text-xs flex items-center gap-2 font-medium">
                                            <i class="fi fi-rr-info text-blue-600"></i> Berkas dataset aktif tidak memuat variabel Set Individu (berfokus pada Set Rumah Tangga).
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <!-- Group 2: Set Data Keluarga dengan Dropdown Accordion -->
                            <div x-show="selectedBlockFilter === 'all' || selectedBlockFilter === 'keluarga'"
                                 class="rounded-xl border border-emerald-200 overflow-hidden transition-all shadow-2xs">
                                <div @click="toggleBlock('keluarga', true)" 
                                     class="p-3 bg-emerald-50/60 flex items-center justify-between cursor-pointer select-none hover:brightness-95 transition-all">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <span class="w-6 h-6 rounded-lg bg-white/80 flex items-center justify-center text-xs text-emerald-900 shadow-2xs shrink-0">
                                            <i class="fi fi-rr-home"></i>
                                        </span>
                                        <h4 class="text-xs font-black uppercase text-emerald-900 truncate">
                                            Set Data Keluarga / Rumah Tangga
                                        </h4>
                                        <span class="px-2 py-0.5 rounded text-[10px] font-mono bg-emerald-100 text-emerald-800 font-bold shrink-0">
                                            {{ count($activeKeluargaCols ?? []) }} Kolom
                                        </span>
                                    </div>

                                    <div class="flex items-center gap-2 shrink-0">
                                        <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-white text-slate-700 shadow-2xs border border-slate-200"
                                              x-text="visibleCountInBlock({{ json_encode(array_keys($activeKeluargaCols ?? [])) }}) + ' / {{ count($activeKeluargaCols ?? []) }} Aktif'">
                                        </span>

                                        <div class="w-6 h-6 rounded-lg bg-white/80 flex items-center justify-center text-slate-600 transition-transform duration-200"
                                             :class="isBlockExpanded('keluarga', true) ? 'rotate-180' : ''">
                                            <i class="fi fi-rr-angle-small-down text-sm"></i>
                                        </div>
                                    </div>
                                </div>

                                <div x-show="isBlockExpanded('keluarga', true)" x-cloak class="p-3 bg-white space-y-2 border-t border-emerald-200">
                                    @if(!empty($activeKeluargaCols) && count($activeKeluargaCols) > 0)
                                        <div class="flex items-center justify-between pb-1.5 border-b border-slate-100 text-[11px]">
                                            <span class="text-slate-500 font-medium">Klik kotak untuk menampilkan atau menyembunyikan kolom:</span>
                                            <div class="flex items-center gap-2">
                                                <button type="button" @click.stop="selectAllInBlock({{ json_encode(array_keys($activeKeluargaCols)) }})" class="px-2.5 py-0.5 rounded bg-emerald-50 text-emerald-700 hover:bg-emerald-100 font-bold transition-colors cursor-pointer text-[10px]">
                                                    <i class="fi fi-rr-check"></i> Pilih Semua ({{ count($activeKeluargaCols) }})
                                                </button>
                                                <button type="button" @click.stop="deselectAllInBlock({{ json_encode(array_keys($activeKeluargaCols)) }})" class="px-2.5 py-0.5 rounded bg-slate-100 text-slate-600 hover:bg-slate-200 font-bold transition-colors cursor-pointer text-[10px]">
                                                    <i class="fi fi-rr-cross-small"></i> Kosongkan
                                                </button>
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
                                            @foreach($activeKeluargaCols as $cKey => $cTitle)
                                                @php
                                                    $searchLower = strtolower($cTitle . ' ' . $cKey);
                                                @endphp
                                                <label x-show="!colModalSearch || '{{ addslashes($searchLower) }}'.includes(colModalSearch.toLowerCase())"
                                                       class="flex items-center gap-2 p-2 rounded-lg border border-slate-200 bg-white hover:bg-emerald-100/60 cursor-pointer text-xs font-bold text-slate-800 transition-colors shadow-2xs">
                                                    <input type="checkbox" id="toggle_col_{{ $cKey }}" name="toggle_col_{{ $cKey }}" aria-label="Tampilkan kolom {{ $cTitle }}" :checked="isColVisible('{{ $cKey }}')" @change="toggleCol('{{ $cKey }}')" class="w-4 h-4 text-emerald-600 rounded border-slate-300 focus:ring-emerald-500">
                                                    <span class="truncate" title="{{ $cTitle }}">{{ $cTitle }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    @else
                                        <div class="p-3 bg-slate-50 rounded-lg border border-dashed border-emerald-200 text-slate-500 text-xs flex items-center gap-2 font-medium">
                                            <i class="fi fi-rr-info text-emerald-600"></i> Berkas dataset aktif tidak memuat variabel Set Keluarga (berfokus pada Set Anggota Keluarga / Individu).
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <!-- Group 3: Variabel Kuesioner Mentah / Tambahan dengan Dropdown Accordion -->
                            @if(!empty($activeExtraCols) && count($activeExtraCols) > 0)
                                <div x-show="selectedBlockFilter === 'all' || selectedBlockFilter === 'extra'"
                                     class="rounded-xl border border-purple-200 overflow-hidden transition-all shadow-2xs">
                                    <div @click="toggleBlock('extra', false)" 
                                         class="p-3 bg-purple-50/60 flex items-center justify-between cursor-pointer select-none hover:brightness-95 transition-all">
                                        <div class="flex items-center gap-2 min-w-0">
                                            <span class="w-6 h-6 rounded-lg bg-white/80 flex items-center justify-center text-xs text-purple-900 shadow-2xs shrink-0">
                                                <i class="fi fi-rr-boxes"></i>
                                            </span>
                                            <h4 class="text-xs font-black uppercase text-purple-900 truncate">
                                                Variabel Kuesioner Mentah / Tambahan (Survei)
                                            </h4>
                                            <span class="px-2 py-0.5 rounded text-[10px] font-mono bg-purple-100 text-purple-800 font-bold shrink-0">
                                                {{ count($activeExtraCols) }} Kolom
                                            </span>
                                        </div>

                                        <div class="flex items-center gap-2 shrink-0">
                                            <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-white text-slate-700 shadow-2xs border border-slate-200"
                                              x-text="visibleCountInBlock({{ json_encode(array_keys($activeExtraCols)) }}) + ' / {{ count($activeExtraCols) }} Aktif'">
                                            </span>

                                            <div class="w-6 h-6 rounded-lg bg-white/80 flex items-center justify-center text-slate-600 transition-transform duration-200"
                                                 :class="isBlockExpanded('extra', false) ? 'rotate-180' : ''">
                                                <i class="fi fi-rr-angle-small-down text-sm"></i>
                                            </div>
                                        </div>
                                    </div>

                                    <div x-show="isBlockExpanded('extra', false)" x-cloak class="p-3 bg-white space-y-2 border-t border-purple-200">
                                        <div class="flex items-center justify-between pb-1.5 border-b border-purple-100 text-xs">
                                            <span class="text-[11px] text-slate-500 font-medium">Centang untuk menampilkan kolom kuesioner tertentu:</span>
                                            <div class="flex items-center gap-2">
                                                <button type="button" @click.stop="selectAllInBlock({{ json_encode(array_keys($activeExtraCols)) }})" class="px-2.5 py-0.5 rounded bg-purple-50 text-purple-700 hover:bg-purple-100 font-bold transition-colors cursor-pointer text-[10px]">
                                                    <i class="fi fi-rr-check"></i> Pilih Semua ({{ count($activeExtraCols) }})
                                                </button>
                                                <button type="button" @click.stop="deselectAllInBlock({{ json_encode(array_keys($activeExtraCols)) }})" class="px-2.5 py-0.5 rounded bg-slate-100 text-slate-600 hover:bg-slate-200 font-bold transition-colors cursor-pointer text-[10px]">
                                                    <i class="fi fi-rr-cross-small"></i> Kosongkan
                                                </button>
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2 max-h-64 overflow-y-auto pr-1">
                                            @foreach($activeExtraCols as $cKey => $cTitle)
                                                @php
                                                    $searchLower = strtolower($cTitle . ' ' . $cKey);
                                                @endphp
                                                <label x-show="!colModalSearch || '{{ addslashes($searchLower) }}'.includes(colModalSearch.toLowerCase())"
                                                       class="flex items-center gap-2 p-2 rounded-lg border border-slate-200 bg-white hover:bg-purple-100/60 cursor-pointer text-xs font-bold text-slate-800 transition-colors shadow-2xs">
                                                    <input type="checkbox" id="toggle_col_{{ $cKey }}" name="toggle_col_{{ $cKey }}" aria-label="Tampilkan kolom {{ $cTitle }}" :checked="isColVisible('{{ $cKey }}')" @change="toggleCol('{{ $cKey }}')" class="w-4 h-4 text-purple-600 rounded border-slate-300 focus:ring-purple-500">
                                                    <span class="truncate" title="{{ $cTitle }}">{{ $cTitle }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            @endif
                        @endif
                    </div>

                    <div class="pt-3 flex flex-wrap items-center justify-between gap-2.5 border-t border-slate-100 shrink-0">
                        <div class="flex items-center gap-3">
                            <button type="button" @click="resetCols()" class="text-xs font-black hover:text-blue-800 transition-colors cursor-pointer text-blue-600 flex items-center gap-1.5">
                                <i class="fi fi-rr-check-circle"></i> <span>Tampilkan Semua Kolom</span>
                            </button>
                            <span class="text-slate-300 font-bold">&bull;</span>
                            <button type="button" @click="deselectAllCols()" class="text-xs font-black hover:text-rose-800 transition-colors cursor-pointer text-rose-600 flex items-center gap-1.5" title="Kosongkan seluruh pilihan variabel">
                                <i class="fi fi-rr-cross-circle"></i> <span>Hapus Semua Variabel</span>
                            </button>
                        </div>
                        <button type="button" @click="showColumnModal = false" class="px-6 py-2.5 rounded-xl font-black text-xs shadow-md transition-all cursor-pointer bg-slate-900 hover:bg-slate-800 text-white flex items-center gap-1.5">
                            <i class="fi fi-rr-check"></i> <span>Selesai & Simpan</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Modal Filter Kolom Pivot Terpusat (Anti-Offscreen, 520px Max Width, & Pinned Footer) -->
            <div x-show="showFilterModal" 
                 x-cloak
                 x-transition:enter="transition ease-out duration-150"
                 x-transition:enter-start="opacity-0"
                 x-transition:enter-end="opacity-100"
                 x-transition:leave="transition ease-in duration-100"
                 x-transition:leave-start="opacity-100"
                 x-transition:leave-end="opacity-0"
                 @keydown.escape.window="closeColumnFilter()"
                 class="padu-filter-overlay fixed inset-0 z-[99999] flex items-center justify-center bg-slate-900/65 p-4 backdrop-blur-xs"
                 style="display: none;">
                
                <!-- Backdrop Click to Close -->
                <div style="position: absolute; inset: 0;" @click="closeColumnFilter()"></div>

                <!-- Modal Dialog Container (Strictly 520px Width Max & Centered) -->
                <div @click.stop 
                     class="padu-filter-card" 
                     style="position: relative; z-index: 100000; width: 100%; max-width: 520px; max-height: 85vh; background: #ffffff; border-radius: 1rem; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35); border: 1px solid #e2e8f0; display: flex; flex-direction: column; overflow: hidden; margin: auto;">
                    
                    <!-- Pinned Header -->
                    <div class="padu-filter-header" style="padding: 1rem 1.25rem; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; flex-shrink: 0;">
                        <div class="flex items-center gap-3 min-w-0">
                            <span class="w-9 h-9 rounded-xl bg-blue-100 text-blue-700 flex items-center justify-center text-sm font-black shrink-0">
                                <i class="fi fi-rr-filter"></i>
                            </span>
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span class="text-[10px] font-black uppercase tracking-wider text-slate-500">Filter Kolom Tabel</span>
                                    <span class="text-[9px] font-black uppercase px-2 py-0.5 rounded-full bg-blue-50 text-blue-700 border border-blue-200 font-mono" x-text="activeFilterType"></span>
                                </div>
                                <h3 class="text-sm font-black text-slate-900 truncate" x-text="activeFilterTitle"></h3>
                            </div>
                        </div>
                        <button type="button" @click="closeColumnFilter()" class="w-8 h-8 rounded-xl hover:bg-slate-200 text-slate-400 hover:text-slate-700 flex items-center justify-center text-lg font-black transition-colors cursor-pointer">
                            &times;
                        </button>
                    </div>

                    <!-- Scrollable Body with graceful height constraints -->
                    <div class="padu-filter-body" style="flex: 1 1 auto; overflow-y: auto; max-height: calc(85vh - 140px); padding: 1rem 1.25rem; display: flex; flex-direction: column; gap: 0.875rem;">
                        
                        <!-- QC Presets -->
                        <template x-if="activeFilterType === 'qc'">
                            <div class="space-y-1.5">
                                <span class="text-[11px] font-bold text-slate-600 block">Pilih Status Validitas:</span>
                                <div class="grid grid-cols-3 gap-2">
                                    <button type="button" @click="setSingleFilterVal('Valid')" class="p-2.5 rounded-xl border border-emerald-300 bg-emerald-50/70 hover:bg-emerald-100 text-emerald-800 text-xs font-bold flex items-center justify-center gap-1.5 cursor-pointer transition-all">
                                        <i class="fi fi-rr-check"></i> Valid
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('Warning')" class="p-2.5 rounded-xl border border-amber-300 bg-amber-50/70 hover:bg-amber-100 text-amber-800 text-xs font-bold flex items-center justify-center gap-1.5 cursor-pointer transition-all">
                                        <i class="fi fi-rr-triangle-warning"></i> Warning
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('Critical')" class="p-2.5 rounded-xl border border-rose-300 bg-rose-50/70 hover:bg-rose-100 text-rose-800 text-xs font-bold flex items-center justify-center gap-1.5 cursor-pointer transition-all">
                                        <i class="fi fi-rr-cross-circle"></i> Critical
                                    </button>
                                </div>
                            </div>
                        </template>

                        <!-- Age Presets & Range -->
                        <template x-if="activeFilterType === 'age'">
                            <div class="bg-blue-50/80 p-3 rounded-xl border border-blue-200 space-y-2 text-xs">
                                <span class="font-extrabold text-blue-900 text-[11px] uppercase tracking-wide flex items-center gap-1">
                                    <i class="fi fi-rr-cake-birthday"></i> <span>Preset Rentang Usia Cepat</span>
                                </span>
                                <div class="grid grid-cols-2 gap-1.5">
                                    <button type="button" @click="setSingleFilterVal('< 5')" class="px-2 py-1.5 bg-white hover:bg-blue-100 border border-blue-300 rounded-lg text-xs font-bold text-blue-800 transition-colors cursor-pointer text-center">
                                        &lt; 5 Thn (Balita)
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('5 - 17')" class="px-2 py-1.5 bg-white hover:bg-blue-100 border border-blue-300 rounded-lg text-xs font-bold text-blue-800 transition-colors cursor-pointer text-center">
                                        5 - 17 Thn (Anak)
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('18 - 40')" class="px-2 py-1.5 bg-white hover:bg-blue-100 border border-blue-300 rounded-lg text-xs font-bold text-blue-800 transition-colors cursor-pointer text-center">
                                        18 - 40 Thn (Pemuda)
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('41 - 59')" class="px-2 py-1.5 bg-white hover:bg-blue-100 border border-blue-300 rounded-lg text-xs font-bold text-blue-800 transition-colors cursor-pointer text-center">
                                        41 - 59 Thn (Dewasa)
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('>= 60')" class="col-span-2 px-2 py-1.5 bg-white hover:bg-blue-100 border border-blue-300 rounded-lg text-xs font-bold text-blue-800 transition-colors cursor-pointer text-center">
                                        &ge; 60 Thn (Lansia)
                                    </button>
                                </div>
                                <div class="pt-2 border-t border-blue-200">
                                    <span class="font-bold text-blue-900 text-[10px] block mb-1">Rentang Usia Kustom:</span>
                                    <div class="flex items-center gap-2">
                                        <input type="number" x-model="filterMinVal" min="0" max="120" placeholder="Min" class="w-1/2 text-xs bg-white border border-slate-300 rounded-lg px-2.5 py-1.5 outline-none focus:ring-2 focus:ring-blue-500">
                                        <span class="text-slate-400 font-bold text-xs">s.d.</span>
                                        <input type="number" x-model="filterMaxVal" min="0" max="120" placeholder="Max" class="w-1/2 text-xs bg-white border border-slate-300 rounded-lg px-2.5 py-1.5 outline-none focus:ring-2 focus:ring-blue-500">
                                        <button type="button" @click="applyFilterRange()" class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs rounded-lg transition-colors cursor-pointer shrink-0">
                                            Set
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </template>

                        <!-- Salary Presets & Range -->
                        <template x-if="activeFilterType === 'salary'">
                            <div class="bg-emerald-50/80 p-3 rounded-xl border border-emerald-200 space-y-2 text-xs">
                                <span class="font-extrabold text-emerald-900 text-[11px] uppercase tracking-wide flex items-center gap-1">
                                    <i class="fi fi-rr-dollar"></i> <span>Preset Rentang Gaji Cepat</span>
                                </span>
                                <div class="grid grid-cols-2 gap-1.5">
                                    <button type="button" @click="setSingleFilterVal('< 1.5 Juta')" class="px-2 py-1.5 bg-white hover:bg-emerald-100 border border-emerald-300 rounded-lg text-xs font-bold text-emerald-800 transition-colors cursor-pointer text-center">
                                        &lt; Rp 1.5 Juta
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('1.5 - 3 Juta')" class="px-2 py-1.5 bg-white hover:bg-emerald-100 border border-emerald-300 rounded-lg text-xs font-bold text-emerald-800 transition-colors cursor-pointer text-center">
                                        Rp 1.5 - 3 Juta
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('3 - 5 Juta')" class="px-2 py-1.5 bg-white hover:bg-emerald-100 border border-emerald-300 rounded-lg text-xs font-bold text-emerald-800 transition-colors cursor-pointer text-center">
                                        Rp 3 - 5 Juta
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('5 - 10 Juta')" class="px-2 py-1.5 bg-white hover:bg-emerald-100 border border-emerald-300 rounded-lg text-xs font-bold text-emerald-800 transition-colors cursor-pointer text-center">
                                        Rp 5 - 10 Juta
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('> 10 Juta')" class="col-span-2 px-2 py-1.5 bg-white hover:bg-emerald-100 border border-emerald-300 rounded-lg text-xs font-bold text-emerald-800 transition-colors cursor-pointer text-center">
                                        &gt; Rp 10 Juta
                                    </button>
                                </div>
                                <div class="pt-2 border-t border-emerald-200">
                                    <span class="font-bold text-emerald-900 text-[10px] block mb-1">Rentang Nominal Kustom:</span>
                                    <div class="flex items-center gap-2">
                                        <input type="number" x-model="filterMinVal" placeholder="Min Rp" class="w-1/2 text-xs bg-white border border-slate-300 rounded-lg px-2.5 py-1.5 outline-none focus:ring-2 focus:ring-emerald-500">
                                        <span class="text-slate-400 font-bold text-xs">-</span>
                                        <input type="number" x-model="filterMaxVal" placeholder="Max Rp" class="w-1/2 text-xs bg-white border border-slate-300 rounded-lg px-2.5 py-1.5 outline-none focus:ring-2 focus:ring-emerald-500">
                                        <button type="button" @click="applyFilterRange()" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs rounded-lg transition-colors cursor-pointer shrink-0">
                                            Set
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </template>

                        <!-- Desil Presets -->
                        <template x-if="activeFilterType === 'desil'">
                            <div class="bg-amber-50/80 p-3 rounded-xl border border-amber-200 space-y-2 text-xs">
                                <span class="font-extrabold text-amber-900 text-[11px] uppercase tracking-wide flex items-center gap-1">
                                    <i class="fi fi-rr-stats"></i> <span>Preset Desil Kesejahteraan</span>
                                </span>
                                <div class="grid grid-cols-2 gap-1.5">
                                    <button type="button" @click="setSingleFilterVal('1')" class="px-2 py-1.5 bg-white hover:bg-rose-100 border border-rose-300 rounded-lg text-xs font-bold text-rose-800 transition-colors cursor-pointer text-center">
                                        Desil 1 (Sangat Miskin)
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('1 - 4')" class="px-2 py-1.5 bg-white hover:bg-amber-100 border border-amber-300 rounded-lg text-xs font-bold text-amber-800 transition-colors cursor-pointer text-center">
                                        Desil 1 - 4 (Bansos)
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('5 - 7')" class="px-2 py-1.5 bg-white hover:bg-blue-100 border border-blue-300 rounded-lg text-xs font-bold text-blue-800 transition-colors cursor-pointer text-center">
                                        Desil 5 - 7 (Menengah)
                                    </button>
                                    <button type="button" @click="setSingleFilterVal('8 - 10')" class="px-2 py-1.5 bg-white hover:bg-emerald-100 border border-emerald-300 rounded-lg text-xs font-bold text-emerald-800 transition-colors cursor-pointer text-center">
                                        Desil 8 - 10 (Mampu)
                                    </button>
                                </div>
                                <div class="pt-2 border-t border-amber-200">
                                    <span class="font-bold text-amber-900 text-[10px] block mb-1">Pilih Angka Desil:</span>
                                    <div class="grid grid-cols-5 gap-1">
                                        <template x-for="d in [1,2,3,4,5,6,7,8,9,10]" :key="d">
                                            <button type="button" @click="toggleFilterVal(String(d))" 
                                                    class="py-1 rounded-lg text-xs font-black transition-colors cursor-pointer border"
                                                    :class="hasFilterVal(String(d)) ? 'bg-amber-600 text-white border-amber-600 shadow-xs' : 'bg-white hover:bg-amber-100 text-slate-700 border-slate-200'"
                                                    x-text="'D' + d">
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </template>

                        <!-- Gender Presets -->
                        <template x-if="activeFilterType === 'gender'">
                            <div class="grid grid-cols-2 gap-2 text-xs">
                                <button type="button" @click="setSingleFilterVal('Laki-laki')" class="p-2.5 rounded-xl border border-blue-300 bg-blue-50/70 hover:bg-blue-100 text-blue-900 text-xs font-black flex items-center justify-center gap-1.5 cursor-pointer transition-all">
                                    <i class="fi fi-rr-user"></i> Laki-laki
                                </button>
                                <button type="button" @click="setSingleFilterVal('Perempuan')" class="p-2.5 rounded-xl border border-pink-300 bg-pink-50/70 hover:bg-pink-100 text-pink-900 text-xs font-black flex items-center justify-center gap-1.5 cursor-pointer transition-all">
                                    <i class="fi fi-rr-user"></i> Perempuan
                                </button>
                            </div>
                        </template>

                        <!-- Search input box -->
                        <div class="relative flex items-center">
                            <i class="fi fi-rr-search text-slate-400 text-xs pointer-events-none" 
                               style="position: absolute; left: 12px; top: 50%; transform: translateY(-50%); z-index: 2;"></i>
                            <input type="text" 
                                   x-model="filterSearchVal" 
                                   @keydown.enter.prevent="applyActiveFilter()"
                                   :placeholder="'Cari / filter kata kunci ' + activeFilterTitle + '...'"
                                   style="padding-left: 36px !important; padding-right: 32px !important;"
                                   class="w-full text-xs bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5 pl-9 pr-8 outline-none focus:ring-2 focus:ring-blue-500 font-medium">
                            <button type="button" 
                                    x-show="filterSearchVal" 
                                    @click="filterSearchVal = ''" 
                                    class="text-slate-400 hover:text-slate-600 text-sm font-bold cursor-pointer"
                                    style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); z-index: 2;">
                                &times;
                            </button>
                        </div>

                        <!-- Special Identity Notice & Bulk Search CTA for NIK / KK -->
                        <template x-if="activeFilterType === 'identity'">
                            <div class="p-3.5 bg-indigo-50/70 border border-indigo-200 rounded-xl space-y-2 text-xs">
                                <div class="flex items-center gap-2 font-extrabold text-indigo-900">
                                    <i class="fi fi-rr-id-badge text-indigo-600 text-sm"></i>
                                    <span>Pencarian Nomor Identitas</span>
                                </div>
                                <p class="text-slate-600 text-[11px] leading-relaxed">
                                    Ketik nomor lengkap atau awalan NIK/KK pada kolom pencarian di atas, lalu tekan <strong>Terapkan Filter</strong> atau tombol Enter.
                                </p>
                                <div class="pt-2 border-t border-indigo-100 flex items-center justify-between">
                                    <span class="text-[11px] text-indigo-700 font-bold">Punya banyak NIK / KK?</span>
                                    <button type="button" @click="closeColumnFilter(); showBulkSearchModal = true;" class="px-3 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg font-black text-xs transition-colors flex items-center gap-1 cursor-pointer shadow-xs">
                                        <i class="fi fi-rr-users-alt"></i> <span>Bulk Search NIK & KK</span>
                                    </button>
                                </div>
                            </div>
                        </template>

                        <!-- Distinct Values Checkbox List (Strictly Contained with 220px max-height scroll) -->
                        <template x-if="activeFilterType !== 'identity'">
                            <div class="padu-filter-list" style="max-height: 220px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 0.75rem; background: #ffffff;">
                                <div class="p-2.5 bg-slate-50 border-b border-slate-200 flex items-center justify-between text-xs font-bold text-slate-700 sticky top-0 z-10">
                                    <button type="button" @click="selectAllFilterVals()" class="text-blue-600 hover:text-blue-800 flex items-center gap-1.5 cursor-pointer">
                                        <i class="fi fi-rr-check-double"></i>
                                        <span x-text="filterSelectedVals.length >= filterDistinctValues.length && filterDistinctValues.length > 0 ? 'Batalkan Semua' : 'Pilih Semua (' + filterDistinctValues.length + ')'"></span>
                                    </button>
                                    <span class="text-[11px] font-mono text-slate-500" x-text="filterSelectedVals.length + ' dipilih'"></span>
                                </div>

                                <div style="padding: 0.5rem; display: flex; flex-direction: column; gap: 0.25rem;">
                                    <template x-for="(item, idx) in filterDistinctValues.filter(v => !filterSearchVal || String(v).toLowerCase().includes(filterSearchVal.toLowerCase()))" :key="idx">
                                        <label class="flex items-center gap-2.5 px-2.5 py-1.5 rounded-lg hover:bg-blue-50 cursor-pointer font-medium text-slate-800 transition-colors"
                                               :class="hasFilterVal(item) ? 'bg-blue-50/90 font-bold text-blue-900 border border-blue-200' : 'border border-transparent'">
                                            <input type="checkbox" 
                                                   :checked="hasFilterVal(item)" 
                                                   @change="toggleFilterVal(item)"
                                                   class="accent-blue-600 rounded cursor-pointer w-4 h-4">
                                            <span class="truncate text-xs" x-text="item"></span>
                                        </label>
                                    </template>

                                    <div x-show="filterDistinctValues.length === 0" class="py-6 text-center text-slate-400 text-xs">
                                        <i class="fi fi-rr-info text-base block mb-1"></i>
                                        Filter teks fleksibel aktif. Ketik nilai di kolom input di atas lalu tekan Terapkan.
                                    </div>
                                </div>
                            </div>
                        </template>

                    </div>

                    <!-- Pinned Footer: ALWAYS 100% visible -->
                    <div class="padu-filter-footer" style="padding: 0.875rem 1.25rem; background: #f8fafc; border-top: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; flex-shrink: 0;">
                        <button type="button" @click="clearActiveFilter()" class="px-3.5 py-2 text-xs font-bold text-rose-600 hover:bg-rose-50 rounded-xl transition-colors cursor-pointer border border-rose-200 flex items-center gap-1.5">
                            <i class="fi fi-rr-trash"></i> <span>Reset Filter</span>
                        </button>
                        <div class="flex items-center gap-2">
                            <button type="button" @click="closeColumnFilter()" class="px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-200 rounded-xl transition-colors cursor-pointer">
                                Batal
                            </button>
                            <button type="button" @click="applyActiveFilter()" class="px-5 py-2 text-xs font-black bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl shadow-md transition-all flex items-center gap-1.5 cursor-pointer">
                                <i class="fi fi-rr-check"></i>
                                <span>Terapkan Filter</span>
                                <span x-show="filterSelectedVals.length > 0" class="px-1.5 py-0.2 rounded-full bg-white text-emerald-800 font-extrabold text-[10px]" x-text="filterSelectedVals.length"></span>
                            </button>
                        </div>
                    </div>

                </div>
            </div>

            <!-- Notice jika seluruh variabel dinonaktifkan -->
            <div x-show="visibleCols.length === 0" x-cloak class="p-3.5 bg-amber-50/90 border border-amber-200 rounded-xl text-xs text-amber-900 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-2xs mb-3">
                <div class="flex items-center gap-2.5">
                    <span class="w-7 h-7 rounded-lg bg-amber-100 text-amber-700 flex items-center justify-center font-bold text-sm shrink-0">
                        <i class="fi fi-rr-info"></i>
                    </span>
                    <span>Seluruh kolom variabel sedang dinonaktifkan/dikosongkan. Anda dapat memilih variabel yang diinginkan melalui menu <strong>Atur Kolom</strong>.</span>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <button type="button" @click="showColumnModal = true" class="px-3 py-1.5 bg-white hover:bg-slate-50 border border-amber-300 text-amber-900 rounded-lg text-xs font-bold transition-all shadow-2xs cursor-pointer flex items-center gap-1">
                        <i class="fi fi-rr-settings-sliders"></i> <span>Atur Kolom</span>
                    </button>
                    <button type="button" @click="resetCols()" class="px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white rounded-lg text-xs font-bold transition-all shadow-2xs cursor-pointer flex items-center gap-1">
                        <i class="fi fi-rr-check-circle"></i> <span>Tampilkan Semua Kolom</span>
                    </button>
                </div>
            </div>

            <!-- TABEL MASTER ADAPTIF DENGAN STICKY HEADER -->
            <div class="overflow-x-auto border border-slate-200 rounded-xl relative shadow-xs scrollbar-thin min-h-[380px]">
                <table class="w-full text-left border-collapse min-w-max">
                    <thead class="sticky top-0 z-20 bg-slate-100 shadow-xs">
                        <tr class="bg-slate-100 border-b border-slate-200">
                            <th class="px-4 py-3 text-xs font-bold text-slate-700 uppercase tracking-wider bg-slate-100">No</th>
                            
                            <!-- QC Status Header dengan Trigger Filter Modal -->
                            <th class="px-4 py-3 text-xs font-bold text-slate-700 uppercase tracking-wider bg-slate-100 whitespace-nowrap">
                                <div class="flex items-center justify-between gap-2">
                                    <span>QC Status</span>
                                    @php
                                        $qsParam = request('quality_status');
                                        $initialQs = array_values(array_filter(
                                            is_array($qsParam) ? $qsParam : explode(',', (string)$qsParam), 
                                            fn($v) => $v !== '' && $v !== 'semua'
                                        ));
                                    @endphp
                                    <button type="button" 
                                            @click="openColumnFilter('quality_status', 'QC Status', 'qc', ['Valid', 'Warning', 'Critical'], {{ json_encode($initialQs) }})" 
                                            class="h-5 min-w-[20px] px-1 rounded transition-colors flex items-center justify-center gap-0.5 cursor-pointer {{ count($initialQs) > 0 ? 'bg-blue-600 text-white font-extrabold text-[10px] shadow-xs' : 'text-slate-400 hover:bg-slate-200 hover:text-slate-700' }}"
                                            title="Filter QC Status">
                                        <i class="fi fi-rr-angle-small-down text-[11px] leading-none"></i>
                                        @if(count($initialQs) > 0)
                                            <span class="text-[10px] font-black">{{ count($initialQs) }}</span>
                                        @endif
                                    </button>
                                </div>
                            </th>

                            <!-- Header Kolom Dinamis dengan Trigger Filter Modal Pivot Excel -->
                            @foreach($activeColumnsMap as $colKey => $colTitle)
                                @php
                                    $reqVal = request($colKey);
                                    $synonymsMap = [
                                        'jenis_kelamin' => ['gender', 'jk', 'sex'],
                                        'usia' => ['umur', 'age'],
                                        'gaji_bulanan' => ['gaji', 'pendapatan', 'income', 'salary', 'penghasilan'],
                                        'desil_nasional' => ['desil', 'desil_kesejahteraan'],
                                        'status_bekerja' => ['pekerjaan', 'status_kerja'],
                                        'nomor_induk_kependudukan' => ['nik', 'no_nik'],
                                        'nomor_kartu_keluarga' => ['kk', 'no_kk'],
                                        'pendidikan' => ['pendidikan_terakhir', 'ijazah_tertinggi_yang_dimiliki'],
                                        'status_kawin' => ['status_pernikahan'],
                                    ];
                                    if (empty($reqVal) && isset($synonymsMap[$colKey])) {
                                        foreach ($synonymsMap[$colKey] as $syn) {
                                            if (request()->has($syn) && !empty(request($syn))) {
                                                $reqVal = request($syn);
                                                break;
                                            }
                                        }
                                    }
                                    $initialSelectedArr = array_values(array_filter(
                                        is_array($reqVal) ? $reqVal : explode(',', (string)$reqVal), 
                                        fn($v) => $v !== '' && $v !== 'semua'
                                    ));

                                    $lowerColKey = strtolower($colKey);
                                    $filterType = 'general';
                                    if (in_array($lowerColKey, ['usia', 'umur', 'age']) || str_contains($lowerColKey, 'usia') || str_contains($lowerColKey, 'umur')) {
                                        $filterType = 'age';
                                    } elseif (in_array($lowerColKey, ['gaji', 'gaji_bulanan', 'pendapatan', 'penghasilan', 'salary', 'income']) || str_contains($lowerColKey, 'gaji') || str_contains($lowerColKey, 'pendapatan')) {
                                        $filterType = 'salary';
                                    } elseif (str_contains($lowerColKey, 'desil')) {
                                        $filterType = 'desil';
                                    } elseif (in_array($lowerColKey, ['jenis_kelamin', 'gender', 'jk', 'sex'])) {
                                        $filterType = 'gender';
                                    } elseif (in_array($lowerColKey, ['nik', 'nomor_induk_kependudukan', 'kk', 'nomor_kartu_keluarga', 'no_nik', 'no_kk', 'id_pelanggan_pln', 'no_telepon', 'nomor_telepon'])) {
                                        $filterType = 'identity';
                                    }
                                @endphp
                                @if(empty($colKey)) @continue @endif
                                @php
                                    $safeColTitle = !empty($colTitle) ? $colTitle : ucwords(str_replace(['_', '-'], ' ', $colKey));
                                @endphp
                                <th x-show="isColVisible('{{ $colKey }}')" class="px-4 py-3 text-xs font-bold text-slate-700 tracking-wider relative group bg-slate-100" style="white-space:normal;width:220px;min-width:180px">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="{{ count($initialSelectedArr) > 0 ? 'text-blue-700 font-extrabold' : '' }}" style="flex:1 1 auto;min-width:0;max-width:220px;overflow-wrap:anywhere;white-space:normal">{{ $safeColTitle }}</span>

                                        <button type="button" 
                                                @click="openColumnFilter('{{ $colKey }}', '{{ addslashes($safeColTitle) }}', '{{ $filterType }}', {{ json_encode($importColumnDistinctValues[$colKey] ?? []) }}, {{ json_encode($initialSelectedArr) }})" 
                                                class="h-5 min-w-[20px] px-1 rounded transition-all flex items-center justify-center gap-0.5 cursor-pointer {{ count($initialSelectedArr) > 0 ? 'bg-blue-600 text-white font-extrabold text-[10px] shadow-sm' : 'text-slate-400 hover:bg-slate-200 hover:text-slate-700' }}"
                                                style="flex:0 0 auto"
                                                title="Filter Kolom {{ $safeColTitle }}">
                                            <i class="fi fi-rr-angle-small-down text-[11px] leading-none"></i>
                                            @if(count($initialSelectedArr) > 0)
                                                <span class="text-[10px] font-black bg-white text-blue-900 px-1 py-0.2 rounded-full">{{ count($initialSelectedArr) }}</span>
                                            @endif
                                        </button>
                                    </div>
                                </th>
                            @endforeach

                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        @forelse($records as $index => $row)
                            <tr class="data-table-row hover:bg-slate-50/80 transition-colors">
                                <td class="px-4 py-3 text-xs text-slate-500 font-bold">{{ $records->firstItem() + $index }}</td>
                                <td class="px-4 py-3 text-xs">
                                    @php
                                        $errList = is_array($row->quality_issues) ? $row->quality_issues : [];
                                        $errCount = count($errList);
                                        $tooltipStr = !empty($errList) ? implode(' | ', $errList) : '';
                                    @endphp
                                    @if($row->quality_status === 'Warning')
                                        <span class="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 font-bold text-[10px] whitespace-nowrap inline-flex w-fit items-center gap-1" title="{{ $tooltipStr }}"><i class="fi fi-rr-triangle-warning"></i> Warning ({{ $errCount }} temuan)</span>
                                    @elseif($row->quality_status === 'Valid' && $errCount === 0)
                                        <span class="px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 font-bold text-[10px] whitespace-nowrap inline-flex w-fit items-center gap-1"><i class="fi fi-rr-check"></i> Valid</span>
                                    @elseif($errCount >= 3)
                                        <span class="px-2.5 py-0.5 rounded-full bg-rose-600 text-white font-black text-[10px] whitespace-nowrap shadow-xs inline-flex w-fit items-center gap-1" title="{{ $tooltipStr }}"><i class="fi fi-rr-cross-circle"></i> {{ $errCount }} EROR TERDETEKSI</span>
                                    @elseif($errCount == 2)
                                        <span class="px-2.5 py-0.5 rounded-full bg-rose-500 text-white font-bold text-[10px] whitespace-nowrap inline-flex w-fit items-center gap-1" title="{{ $tooltipStr }}"><i class="fi fi-rr-cross-circle"></i> 2 EROR</span>
                                    @elseif($row->quality_status === 'Warning')
                                        <span class="px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 font-bold text-[10px] whitespace-nowrap inline-flex w-fit items-center gap-1" title="{{ $tooltipStr }}"><i class="fi fi-rr-triangle-warning"></i> Warning (1 Eror)</span>
                                    @else
                                        <span class="px-2.5 py-0.5 rounded-full bg-rose-100 text-rose-800 font-bold text-[10px] whitespace-nowrap inline-flex w-fit items-center gap-1" title="{{ $tooltipStr }}"><i class="fi fi-rr-cross-circle"></i> Critical (1 Eror)</span>
                                    @endif
                                    <div>
                                        <button type="button" @click="openPreview({{ $row->id }})" aria-label="Detail baris {{ $records->firstItem() + $index }}" class="data-row-action mt-1 text-[11px] font-semibold text-blue-700 hover:underline focus-visible:underline">
                                            Detail
                                        </button>
                                    </div>
                                </td>

                                <!-- Dynamic Cell Values -->
                                @foreach($activeColumnsMap as $colKey => $colTitle)
                                    @if(empty($colKey)) @continue @endif
                                    <td x-show="isColVisible('{{ $colKey }}')" class="px-4 py-3 text-xs text-slate-800 whitespace-nowrap">
                                        @if($colKey === 'nomor_induk_kependudukan' || $colKey === 'nik')
                                            <span class="font-mono font-bold text-slate-900">
                                                <span x-show="isMasked">{{ $row->masked_nik ?? '****************' }}</span>
                                                <span x-show="!isMasked" x-cloak>{{ $row->$colKey ?? '-' }}</span>
                                            </span>
                                        @elseif($colKey === 'nomor_kartu_keluarga' || $colKey === 'no_kk' || $colKey === 'nomor_kartu_keluarga_kel')
                                            <span class="font-mono text-slate-800">
                                                <span x-show="isMasked">{{ $row->masked_kk ?? '****************' }}</span>
                                                <span x-show="!isMasked" x-cloak>{{ $row->$colKey ?? '-' }}</span>
                                            </span>
                                        @elseif($colKey === 'nama' || $colKey === 'nama_lengkap')
                                            <span class="font-bold text-slate-900">
                                                <span x-show="isMasked">{{ $row->masked_nama ?? '***' }}</span>
                                                <span x-show="!isMasked" x-cloak>{{ $row->$colKey ?? '-' }}</span>
                                            </span>
                                        @elseif($colKey === 'desil_nasional' || $colKey === 'desil')
                                            <span class="px-2 py-0.5 rounded bg-blue-100 text-blue-800 font-bold text-[11px]">Desil {{ $row->$colKey ?? '-' }}</span>
                                        @elseif($colKey === 'tanggal_lahir')
                                            <span>{{ !empty($row->tanggal_lahir) ? (is_object($row->tanggal_lahir) ? $row->tanggal_lahir->format('d/m/Y') : date('d/m/Y', strtotime($row->tanggal_lahir))) : '-' }}</span>
                                        @else
                                            @php
                                                $rawVal = $row->$colKey ?? null;
                                                $translatedLabel = \App\Services\MetadataTranslatorService::translate($colKey, $rawVal, $row);
                                            @endphp
                                            @if($translatedLabel !== null)
                                                <span class="px-2 py-0.5 rounded-md bg-blue-50 text-blue-800 font-bold text-[11px] border border-blue-200 shadow-2xs inline-flex items-center gap-1.5 max-w-[280px] truncate" 
                                                      title="Kode Asli: {{ $rawVal }} &bull; {{ $translatedLabel }}">
                                                    <span class="truncate font-bold">{{ $translatedLabel }}</span>
                                                    <span class="text-[10px] text-blue-500 font-mono font-normal shrink-0">({{ $rawVal }})</span>
                                                </span>
                                            @else
                                                @php
                                                    if (is_numeric($rawVal) && strlen((string)$rawVal) < 15) {
                                                        $displayVal = number_format((float)$rawVal, (floor((float)$rawVal) == (float)$rawVal ? 0 : 2), ',', '.');
                                                    } else {
                                                        $displayVal = $rawVal ?: '-';
                                                    }
                                                @endphp
                                                <span class="font-semibold text-slate-900">{{ $displayVal }}</span>
                                            @endif
                                        @endif
                                    </td>
                                @endforeach

                            </tr>
                        @empty
                            @php
                                $trimmedSearch = trim($search ?? '');
                                $digitsOnly = preg_replace('/\D/', '', $trimmedSearch);
                                $digitLen = strlen($digitsOnly);
                                
                                // 1. Diagnostik Kesalahan Format / Input Error
                                $isInputError = false;
                                $errorBadge = '';
                                $errorTitle = '';
                                $errorMessage = '';
                                $errorTip = '';
                                
                                // Cek apakah user berniat mencari NIK / KK tapi panjang digit salah
                                if ($searchBy === 'nik' || $searchBy === 'kk' || (!empty($trimmedSearch) && preg_match('/^[0-9\s.-]+$/', $trimmedSearch) && $digitLen >= 6 && $digitLen <= 25)) {
                                    if ($digitLen !== 16) {
                                        $isInputError = true;
                                        $errorBadge = 'Indikasi Input Error • Jumlah Digit Tidak Standar';
                                        $errorTitle = 'Panjang Nomor Identitas Tidak Standar (' . $digitLen . ' Digit)';
                                        $errorMessage = 'Anda memasukkan ' . $digitLen . ' digit angka ("' . e($digitsOnly) . '"). Di Indonesia, standar baku Nomor Induk Kependudukan (NIK) dan Nomor Kartu Keluarga (KK) selalu terdiri dari tepat 16 digit.';
                                        $errorTip = ($digitLen < 16) 
                                            ? 'Angka kurang ' . (16 - $digitLen) . ' digit. Periksa apakah ada angka 0 di depan atau angka akhir yang terpotong saat copy-paste.'
                                            : 'Angka berlebih ' . ($digitLen - 16) . ' digit. Periksa apakah ada spasi atau karakter ganda yang ikut terketik.';
                                    }
                                } 
                                // Cek jika memilih kolom NIK / KK tapi memasukkan karakter huruf
                                elseif (($searchBy === 'nik' || $searchBy === 'kk') && !empty($trimmedSearch) && preg_match('/[a-zA-Z]/', $trimmedSearch)) {
                                    $isInputError = true;
                                    $errorBadge = 'Indikasi Input Error • Tipe Karakter Tidak Cocok';
                                    $errorTitle = 'Target Kolom ' . strtoupper($searchBy) . ' Hanya Menerima Angka';
                                    $errorMessage = 'Anda memilih target pencarian kolom ' . strtoupper($searchBy) . ', namun kata kunci "' . e($trimmedSearch) . '" mengandung huruf. Kolom ' . strtoupper($searchBy) . ' murni berisi 16 digit angka.';
                                    $errorTip = 'Ganti target pencarian ke "Semua Kolom" atau "Nama Lengkap" jika Anda mencari nama orang.';
                                }
                                // Cek simbol aneh / SQL syntax typo
                                elseif (!empty($trimmedSearch) && preg_match('/[\'"><}{;=]/', $trimmedSearch)) {
                                    $isInputError = true;
                                    $errorBadge = 'Indikasi Input Error • Karakter Simbol Tidak Valid';
                                    $errorTitle = 'Terdapat Karakter Simbol yang Tidak Dikenali';
                                    $errorMessage = 'Pencarian mengandung karakter simbol khusus (' . e($trimmedSearch) . ') yang tidak sesuai dengan format data kependudukan.';
                                    $errorTip = 'Hapus karakter tanda kutip, kurung kurawal, atau simbol perbandingan kecuali tanda hubung (-) atau titik (.)';
                                }

                                // 2. Kumpulkan Semua Kriteria Aktif
                                $activeCriteria = [];
                                if (!empty($nlqInfo['tags'])) {
                                    foreach ($nlqInfo['tags'] as $t) {
                                        $activeCriteria[] = [
                                            'type' => 'nlq',
                                            'label' => $t,
                                            'is_missing' => str_contains($t, '(Kolom N/A)')
                                        ];
                                    }
                                } elseif (!empty($trimmedSearch)) {
                                    $activeCriteria[] = [
                                        'type' => 'keyword',
                                        'label' => 'Kata Kunci: "' . $trimmedSearch . '" (' . ($searchBy === 'all' ? 'Semua Kolom' : $searchBy) . ')',
                                        'is_missing' => false
                                    ];
                                }

                                if ($desil !== 'semua' && !empty($desil)) {
                                    $activeCriteria[] = [
                                        'type' => 'filter',
                                        'label' => 'Desil ' . $desil,
                                        'is_missing' => false
                                    ];
                                }
                                if ($qualityStatus !== 'semua' && !empty($qualityStatus)) {
                                    $activeCriteria[] = [
                                        'type' => 'filter',
                                        'label' => 'Status QC: ' . $qualityStatus,
                                        'is_missing' => false
                                    ];
                                }
                                if (!empty($bulkSearch)) {
                                    $activeCriteria[] = [
                                        'type' => 'filter',
                                        'label' => 'Bulk Search ' . strtoupper($bulkField ?? 'NIK'),
                                        'is_missing' => false
                                    ];
                                }

                                // Deteksi apakah ada filter wilayah aktif
                                $hasWilayahFilter = false;
                                foreach ($activeCriteria as $ac) {
                                    if (str_contains(strtolower($ac['label']), 'wilayah:')) {
                                        $hasWilayahFilter = true;
                                        break;
                                    }
                                }
                            @endphp
                            <tr>
                                <td colspan="{{ count($activeColumnsMap) + 3 }}" class="px-4 py-12 text-center">
                                    <div class="max-w-2xl mx-auto space-y-5 py-4">
                                        
                                        @if($isInputError)
                                            <!-- KONDISI A: INDIKASI FORMAT / INPUT ERROR -->
                                            <div class="p-6 rounded-2xl bg-rose-50/70 border border-rose-200 text-slate-800 space-y-4 shadow-xs">
                                                <div class="w-14 h-14 rounded-2xl bg-rose-100 text-rose-600 flex items-center justify-center text-2xl font-black mx-auto shadow-xs">
                                                    <i class="fi fi-rr-exclamation"></i>
                                                </div>
                                                <div class="space-y-1.5">
                                                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[11px] font-black uppercase tracking-wider bg-rose-100 text-rose-800 border border-rose-300">
                                                        <i class="fi fi-rr-shield-exclamation text-xs"></i> {{ $errorBadge }}
                                                    </span>
                                                    <h3 class="font-extrabold text-base text-rose-950">{{ $errorTitle }}</h3>
                                                    <p class="text-xs text-rose-900/80 leading-relaxed max-w-lg mx-auto">{{ $errorMessage }}</p>
                                                </div>

                                                <div class="p-3.5 bg-white/90 rounded-xl border border-rose-200 text-left text-xs text-rose-900 space-y-1 shadow-2xs">
                                                    <div class="font-black text-rose-950 flex items-center gap-1.5">
                                                        <i class="fi fi-rr-bulb text-amber-600 text-sm"></i> Petunjuk Perbaikan:
                                                    </div>
                                                    <p class="text-[11.5px] text-slate-700 leading-normal">{{ $errorTip }}</p>
                                                </div>

                                                <!-- Rekomendasi Tombol Tindakan Cepat -->
                                                <div class="pt-2 flex flex-wrap items-center justify-center gap-2">
                                                    @if($searchBy !== 'all')
                                                        <a href="{{ route('dtsen.data', array_merge(request()->all(), ['search_by' => 'all'])) }}#tabel-data" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-black shadow-xs inline-flex items-center gap-1.5 transition-all cursor-pointer">
                                                            <i class="fi fi-rr-search-alt"></i> <span>Cari di Semua Kolom</span>
                                                        </a>
                                                    @endif
                                                    <a href="{{ route('dtsen.data', array_merge(request()->except('search'), ['page' => 1])) }}#tabel-data" class="px-4 py-2 bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 rounded-xl text-xs font-black shadow-2xs inline-flex items-center gap-1.5 transition-all cursor-pointer">
                                                        <i class="fi fi-rr-cross-small"></i> <span>Kosongkan Kata Kunci</span>
                                                    </a>
                                                    <a href="{{ route('dtsen.data') }}#tabel-data" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs font-black shadow-xs inline-flex items-center gap-1.5 transition-all cursor-pointer">
                                                        <i class="fi fi-rr-refresh"></i> <span>Reset Semua Filter</span>
                                                    </a>
                                                </div>
                                            </div>

                                        @else
                                            <!-- KONDISI B: FORMAT VALID TETAPI DATA TIDAK SESUAI -->
                                            <div class="p-6 rounded-2xl bg-slate-50/90 border border-slate-200 text-slate-800 space-y-4 shadow-xs">
                                                <div class="w-14 h-14 rounded-2xl bg-amber-100 text-amber-700 flex items-center justify-center text-2xl font-black mx-auto shadow-xs">
                                                    <i class="fi fi-rr-search"></i>
                                                </div>
                                                <div class="space-y-1.5">
                                                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-[11px] font-black uppercase tracking-wider bg-amber-100 text-amber-800 border border-amber-300">
                                                        <i class="fi fi-rr-info text-xs"></i> Format Pencarian Valid &bull; 0 Data Sesuai
                                                    </span>
                                                    <h3 class="font-extrabold text-base text-slate-900">Tidak Ditemukan Data yang Memenuhi Seluruh Kriteria</h3>
                                                    <p class="text-xs text-slate-600 leading-relaxed max-w-xl mx-auto">
                                                        Sistem telah memeriksa seluruh <strong>{{ number_format($totalSystemRows ?? $totalRows) }}</strong> baris penduduk pada berkas <em>"{{ $activeDatasetFile ?? 'Dataset Aktif' }}"</em>, namun tidak ditemukan individu yang memenuhi seluruh kriteria di bawah ini secara bersamaan.
                                                    </p>
                                                </div>

                                                <!-- Chips Kriteria Aktif -->
                                                @if(!empty($activeCriteria))
                                                    <div class="p-3 bg-white rounded-xl border border-slate-200 text-left space-y-2 shadow-2xs">
                                                        <div class="text-[11px] font-black text-slate-500 uppercase tracking-wider flex items-center gap-1.5">
                                                            <i class="fi fi-rr-filter text-blue-600"></i> Kriteria yang Sedang Diterapkan ({{ count($activeCriteria) }} Kriteria):
                                                        </div>
                                                        <div class="flex flex-wrap items-center gap-1.5">
                                                            @foreach($activeCriteria as $crit)
                                                                @if($crit['is_missing'])
                                                                    <span class="px-2.5 py-1 rounded-lg bg-amber-50 text-amber-800 border border-amber-200 text-[11px] font-bold flex items-center gap-1" title="Kolom ini belum tersedia di dataset aktif">
                                                                        <i class="fi fi-rr-exclamation text-amber-600"></i> {{ $crit['label'] }}
                                                                    </span>
                                                                @else
                                                                    <span class="px-2.5 py-1 rounded-lg bg-indigo-50 text-indigo-900 border border-indigo-200 text-[11px] font-extrabold flex items-center gap-1">
                                                                        <i class="fi fi-rr-check text-emerald-600"></i> {{ $crit['label'] }}
                                                                    </span>
                                                                @endif
                                                            @endforeach
                                                        </div>
                                                    </div>
                                                @endif

                                                <!-- Followback Action Buttons (Solusi Cepat) -->
                                                <div class="pt-2 flex flex-wrap items-center justify-center gap-2">
                                                    @if($hasWilayahFilter && !empty($trimmedSearch))
                                                        <a href="{{ route('dtsen.data', array_merge(request()->all(), ['search' => trim(preg_replace('/\b(di\s+[a-zA-Z0-9\s]+|wilayah\s+[a-zA-Z0-9\s]+|kecamatan\s+[a-zA-Z0-9\s]+)\b/i', ' ', $trimmedSearch))])) }}#tabel-data" class="px-3.5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-black shadow-xs inline-flex items-center gap-1.5 transition-all cursor-pointer" title="Cari kriteria yang sama tanpa dibatasi wilayah">
                                                            <i class="fi fi-rr-marker"></i> <span>Cari Tanpa Filter Wilayah</span>
                                                        </a>
                                                    @endif

                                                    @if($searchBy !== 'all')
                                                        <a href="{{ route('dtsen.data', array_merge(request()->all(), ['search_by' => 'all'])) }}#tabel-data" class="px-3.5 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-black shadow-xs inline-flex items-center gap-1.5 transition-all cursor-pointer">
                                                            <i class="fi fi-rr-expand"></i> <span>Perluas ke Semua Kolom</span>
                                                        </a>
                                                    @endif

                                                    @if(($desil !== 'semua' && !empty($desil)) || ($qualityStatus !== 'semua' && !empty($qualityStatus)))
                                                        <a href="{{ route('dtsen.data', array_merge(request()->except(['desil', 'quality_status']), ['page' => 1])) }}#tabel-data" class="px-3.5 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-xl text-xs font-black shadow-xs inline-flex items-center gap-1.5 transition-all cursor-pointer">
                                                            <i class="fi fi-rr-filter-slash"></i> <span>Longgarkan Filter Desil & QC</span>
                                                        </a>
                                                    @endif

                                                    @if(!empty($trimmedSearch))
                                                        <a href="{{ route('dtsen.data', array_merge(request()->except('search'), ['page' => 1])) }}#tabel-data" class="px-3.5 py-2 bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 rounded-xl text-xs font-black shadow-2xs inline-flex items-center gap-1.5 transition-all cursor-pointer">
                                                            <i class="fi fi-rr-cross-small"></i> <span>Hapus Pencarian</span>
                                                        </a>
                                                    @endif

                                                    <a href="{{ route('dtsen.data') }}#tabel-data" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs font-black shadow-xs inline-flex items-center gap-1.5 transition-all cursor-pointer">
                                                        <i class="fi fi-rr-refresh"></i> <span>Reset Semua Filter</span>
                                                    </a>
                                                </div>
                                            </div>
                                        @endif

                                        <!-- PUSTAKA SINONIM OTOMATIS (SMART NLQ ASSISTANT) -->
                                        <div class="text-left text-xs bg-white p-4 sm:p-5 rounded-2xl border border-indigo-100 shadow-sm space-y-3">
                                            <div class="flex items-center justify-between border-b border-slate-100 pb-2.5">
                                                <span class="font-black text-slate-900 text-xs flex items-center gap-2">
                                                    <span class="w-6 h-6 rounded-lg bg-indigo-100 text-indigo-700 flex items-center justify-center text-xs"><i class="fi fi-rr-sparkles"></i></span>
                                                    Pustaka Sinonim Otomatis DTSEN (Padu Smart NLQ)
                                                </span>
                                                <span class="text-[10px] bg-emerald-50 text-emerald-700 border border-emerald-200 px-2 py-0.5 rounded-full font-extrabold uppercase tracking-wider">
                                                    <i class="fi fi-rr-check text-[9px]"></i> Aktif & Siap Pakai
                                                </span>
                                            </div>
                                            <p class="text-[11.5px] text-slate-600 font-medium leading-relaxed">
                                                Aplikasi PADU secara otomatis menyamakan kata-kata populer di bawah ini, sehingga Anda dapat mengetik istilah umum sehari-hari secara bebas tanpa khawatir perbedaan istilah dalam tabel:
                                            </p>
                                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5 text-[11px]">
                                                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200/90 space-y-1">
                                                    <div class="font-extrabold text-slate-800 flex items-center gap-1"><i class="fi fi-rr-venus-mars text-indigo-600"></i> Jenis Kelamin:</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">wanita</strong> = perempuan = cewek = p / w</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">pria</strong> = laki-laki = cowok = l / m</div>
                                                </div>
                                                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200/90 space-y-1">
                                                    <div class="font-extrabold text-slate-800 flex items-center gap-1"><i class="fi fi-rr-heart text-rose-600"></i> Status Kawin:</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">lajang</strong> = single = bujang = belum kawin</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">menikah</strong> = kawin | <strong class="text-indigo-700">janda/duda</strong> = cerai</div>
                                                </div>
                                                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200/90 space-y-1">
                                                    <div class="font-extrabold text-slate-800 flex items-center gap-1"><i class="fi fi-rr-briefcase text-amber-600"></i> Pekerjaan / Profesi:</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">irt</strong> = ibu rumah tangga</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">tani</strong> = petani | <strong class="text-indigo-700">sopir</strong> = driver / ojek</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">pedagang</strong> = wiraswasta | <strong class="text-indigo-700">nakes</strong> = bidan/perawat</div>
                                                </div>
                                                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200/90 space-y-1">
                                                    <div class="font-extrabold text-slate-800 flex items-center gap-1"><i class="fi fi-rr-graduation-cap text-blue-600"></i> Pendidikan:</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">sma</strong> = smk = slta = aliyah = kejuruan</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">sarjana</strong> = s1 = universitas / kuliah</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">smp</strong> = sltp = mts | <strong class="text-indigo-700">sd</strong> = dasar = mi</div>
                                                </div>
                                                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200/90 space-y-1">
                                                    <div class="font-extrabold text-slate-800 flex items-center gap-1"><i class="fi fi-rr-users text-emerald-600"></i> Hubungan Keluarga (SHDK):</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">kepala keluarga</strong> = kk = krt</div>
                                                    <div class="text-slate-600 leading-normal">istri | anak | cucu | orang tua / mertua</div>
                                                </div>
                                                <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200/90 space-y-1">
                                                    <div class="font-extrabold text-slate-800 flex items-center gap-1"><i class="fi fi-rr-calendar text-purple-600"></i> Kelompok Umur:</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">balita</strong> (&le; 5 thn) | <strong class="text-indigo-700">anak</strong> (&lt; 18 thn)</div>
                                                    <div class="text-slate-600 leading-normal"><strong class="text-indigo-700">remaja</strong> (12-25) | <strong class="text-indigo-700">lansia</strong> (&ge; 60 thn)</div>
                                                </div>
                                            </div>
                                        </div>

                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <!-- FALLBACK CARD UNTUK VARIABEL BARU YANG BELUM TERLATIH -->
            @if(!empty($untrainedColumns) && count($untrainedColumns) > 0)
                <div class="mt-4 p-4 sm:p-5 bg-amber-50/70 border border-amber-200/90 rounded-2xl flex flex-col md:flex-row items-start md:items-center justify-between gap-4 shadow-2xs">
                    <div class="space-y-1.5 flex-1 min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="w-7 h-7 rounded-lg bg-amber-100 text-amber-800 flex items-center justify-center text-xs font-black shrink-0">
                                <i class="fi fi-rr-triangle-warning"></i>
                            </span>
                            <h4 class="text-xs sm:text-sm font-extrabold text-amber-950 tracking-tight">
                                Variabel Baru Terdeteksi (Fallback Kolom): Ditemukan {{ count($untrainedColumns) }} Kolom Belum Terlatih
                            </h4>
                            <span class="px-2 py-0.5 rounded-full bg-amber-200/90 text-amber-900 text-[10px] font-black uppercase tracking-wider">
                                {{ count($untrainedColumns) }} Kolom Baru
                            </span>
                        </div>
                        <p class="text-xs text-amber-800 leading-relaxed">
                            Periksa contoh nilai, tentukan label sendiri, atau jalankan pembelajaran otomatis untuk mengenali tipe dan pola nilai. Data contoh sensitif disamarkan.
                        </p>
                        <div class="space-y-2 pt-1 max-h-80 overflow-y-auto pr-1">
                            @foreach($untrainedColumns as $uKey => $uLabel)
                                @php
                                    $unmappedLabel = is_array($uLabel) ? ($uLabel['label'] ?? 'Variabel belum dipetakan') : $uLabel;
                                    $unmappedSamples = is_array($uLabel) ? ($uLabel['samples'] ?? []) : [];
                                @endphp
                                <div class="rounded-xl bg-white border border-amber-200 p-3 space-y-2">
                                    <div class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                        <strong class="text-xs font-mono text-amber-800">{{ strtoupper($uKey) }}</strong>
                                        <span class="text-xs text-slate-700">{{ $unmappedLabel }}</span>
                                    </div>
                                    <div class="flex flex-wrap gap-1.5 items-center">
                                        <span class="text-[10px] font-bold uppercase text-slate-500">Contoh nilai:</span>
                                        @forelse($unmappedSamples as $sample)
                                            <span class="px-2 py-0.5 rounded-md bg-slate-100 border border-slate-200 text-[11px] text-slate-700">{{ $sample }}</span>
                                        @empty
                                            <span class="text-[11px] text-slate-500">Belum ada contoh non-kosong.</span>
                                        @endforelse
                                    </div>
                                    <form method="POST" action="{{ route('dtsen.map-unknown-variable') }}" class="flex flex-col sm:flex-row gap-2">
                                        @csrf
                                        <input type="hidden" name="column" value="{{ $uKey }}">
                                        <input name="label" required maxlength="160" placeholder="Masukkan arti variabel, contoh: Status kepemilikan air minum" class="flex-1 rounded-lg border-slate-300 text-xs px-3 py-2">
                                        <button class="px-3 py-2 rounded-lg bg-amber-700 hover:bg-amber-800 text-white text-xs font-bold">Simpan label</button>
                                    </form>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="shrink-0 w-full md:w-auto">
                        <button type="button" 
                                @click="trainNewColumns()" 
                                :disabled="trainingLoading"
                                class="w-full md:w-auto px-4 py-2.5 bg-amber-700 hover:bg-amber-800 text-white font-extrabold text-xs rounded-xl shadow-xs transition-all flex items-center justify-center gap-2 cursor-pointer disabled:opacity-50">
                            <i class="fi" :class="trainingLoading ? 'fi-rr-spinner animate-spin' : 'fi-rr-bolt'"></i>
                            <span x-text="trainingLoading ? 'Mempelajari Variabel...' : '⚡ Pelajari & Daftarkan Variabel Baru Ini'"></span>
                        </button>
                    </div>
                </div>
            @endif

            <!-- PAGINATION -->
            <div class="flex flex-col lg:flex-row items-center justify-between gap-3 pt-3 border-t border-slate-200/80">
                <div class="text-xs text-slate-600 flex flex-wrap items-center gap-2">
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-blue-50 text-blue-700 border border-blue-200 font-extrabold shadow-2xs">
                        <i class="fi fi-rr-document"></i>
                        <span>Halaman {{ number_format($records->currentPage()) }} dari {{ number_format($records->lastPage()) }} Halaman</span>
                    </span>
                    <span class="text-slate-300 font-bold hidden sm:inline">&bull;</span>
                    <span class="font-medium text-slate-600">
                        Menampilkan <strong>{{ number_format($records->firstItem() ?: 0) }}</strong> s.d. <strong>{{ number_format($records->lastItem() ?: 0) }}</strong> dari <strong>{{ number_format($records->total()) }}</strong> total data terdaftar
                    </span>
                </div>
                <div>
                    {{ $records->links() }}
                </div>
            </div>

            @if(($totalSystemRows ?? 0) > 0)
                @if(!empty($summaryDeferred))
                    <section class="mt-5 rounded-2xl border border-slate-200 bg-white p-4 space-y-2">
                        <h3 class="font-extrabold text-sm text-slate-900">Ringkasan QC seluruh dataset</h3>
                        <p class="text-xs text-slate-600">Status setiap baris pada tabel sudah diperiksa. Ringkasan seluruh kolom membutuhkan pemindaian tambahan yang bisa memakan waktu.</p>
                        <a class="inline-block text-xs font-bold text-blue-700 underline"
                           href="{{ route('dtsen.data', array_merge(request()->query(), ['full_qc' => 1])) }}#tabel-data">
                            Hitung ringkasan QC lengkap
                        </a>
                    </section>
                @else
                <section class="mt-5 rounded-2xl border border-slate-200 bg-white p-4 space-y-3">
                    <h3 class="font-extrabold text-sm text-slate-900">Audit QC seluruh variabel</h3>
                    @if(!empty($metadataQc['error']))
                        <p class="text-xs text-rose-800">Kamus aktif gagal dibaca. Pemeriksaan aturan belum lengkap. {{ $metadataQc['error'] }}</p>
                    @else
                        <p class="text-xs text-slate-600">
                            Semua kolom data diperiksa untuk nilai kosong.
                            {{ count($qcCoverage['checked_columns'] ?? []) }} kolom memiliki aturan nilai aktif.
                            {{ count($qcCoverage['without_rules'] ?? []) }} kolom belum memiliki aturan nilai.
                            Temuan mengikuti pencarian dan filter saat ini.
                        </p>
                        @if(request('qc_column'))
                            <a class="text-xs font-bold text-blue-700 underline" href="{{ route('dtsen.data', request()->except(['page', 'qc_column'])) }}#tabel-data">Hapus filter temuan QC</a>
                        @endif
                        @if(!empty($qcFindings))
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-2 max-h-80 overflow-y-auto">
                                @foreach($qcFindings as $finding)
                                    <div class="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 flex items-center justify-between gap-3">
                                        <div class="min-w-0">
                                            <div class="text-xs font-bold text-slate-900 break-words">{{ $finding['label'] }}</div>
                                            <div class="text-xs text-amber-800">{{ number_format($finding['count'], 0, ',', '.') }} baris tidak sesuai aturan</div>
                                        </div>
                                        <a class="text-xs font-bold text-amber-900 underline shrink-0" href="{{ route('dtsen.data', array_merge(request()->except(['page', 'qc_column']), ['qc_column' => $finding['column']])) }}#tabel-data">Lihat baris</a>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <p class="text-xs font-semibold text-emerald-800">Tidak ada pelanggaran aturan aktif pada hasil ini.</p>
                        @endif
                        @if(!empty($unruledLabels))
                            <details class="text-xs text-slate-700">
                                <summary class="cursor-pointer font-bold">Kolom tanpa aturan nilai ({{ count($unruledLabels) }})</summary>
                                <div class="mt-2 max-h-60 overflow-y-auto grid grid-cols-1 md:grid-cols-2 gap-1">
                                    @foreach($unruledLabels as $label)<div>{{ $label }}</div>@endforeach
                                </div>
                            </details>
                        @endif
                        @if(!empty($qcCoverage['skipped']))
                            <details class="text-xs text-amber-900">
                                <summary class="cursor-pointer font-bold">Aturan yang belum dapat dijalankan ({{ count($qcCoverage['skipped']) }})</summary>
                                @foreach($qcCoverage['skipped'] as $skip)
                                    <div>{{ $skip['column'] }} · {{ $skip['reason'] }}</div>
                                @endforeach
                            </details>
                        @endif
                    @endif
                </section>
                <section class="mt-5 rounded-2xl border border-amber-200 bg-amber-50/60 p-4 space-y-3">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h3 class="font-extrabold text-sm text-amber-950 flex items-center gap-2">
                                <i class="fi fi-rr-triangle-warning"></i> Insight nilai kosong
                            </h3>
                            <p class="text-xs text-amber-900 mt-1">Pemeriksaan seluruh hasil sesuai pencarian dan filter saat ini. Nilai kosong atau hanya spasi masuk kategori kuning untuk ditinjau. Angka 0 tetap dianggap terisi.</p>
                        </div>
                        @if(request('missing_column'))
                            <a class="text-xs font-bold text-amber-900 underline" href="{{ route('dtsen.data', request()->except(['page', 'missing_column'])) }}#tabel-data">Hapus filter nilai kosong</a>
                        @endif
                    </div>
                    @if(empty($missingValues))
                        <p class="text-xs font-semibold text-emerald-800">Tidak ditemukan nilai kosong pada hasil ini.</p>
                    @else
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-2 max-h-80 overflow-y-auto">
                            @foreach($missingValues as $finding)
                                <div class="rounded-xl bg-white border border-amber-200 px-3 py-2 flex items-center justify-between gap-3">
                                    <div class="min-w-0">
                                        <div class="text-xs font-bold text-slate-900 break-words">{{ $finding['label'] }}</div>
                                        <div class="text-xs text-amber-800">{{ number_format($finding['count'], 0, ',', '.') }} baris kosong</div>
                                    </div>
                                    <a class="text-xs font-bold text-amber-900 underline shrink-0" href="{{ route('dtsen.data', array_merge(request()->except(['page', 'missing_column']), ['missing_column' => $finding['column']])) }}#tabel-data">Lihat baris</a>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
                @endif
            @endif

            @if(!empty($aggregateInsight))
                <!-- SECTION RINGKASAN EKSEKUTIF & INSIGHT ANALITIK (HUMAN, CLEAN, DETERMINISTIK) -->
                <div class="mt-6 pt-6 border-t border-slate-200 space-y-5">
                    
                    <!-- Header Insight -->
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between pb-4 border-b border-slate-200/80 gap-3">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-slate-100 text-slate-800 flex items-center justify-center text-lg shrink-0 border border-slate-200">
                                <i class="fi fi-rr-chart-histogram"></i>
                            </div>
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-slate-100 text-slate-700 border border-slate-200">
                                        Rekapitulasi Wilayah
                                    </span>
                                    <span class="text-xs text-slate-400">&bull;</span>
                                    <span class="text-xs font-semibold text-slate-500">Hasil Hitungan Komputasi OLAP</span>
                                </div>
                                <h3 class="text-base font-extrabold text-slate-900 mt-0.5">
                                    {{ $aggregateInsight['clean_target_label'] }} menurut {{ $aggregateInsight['dimension_label'] }}
                                </h3>
                            </div>
                        </div>

                        <div class="text-xs text-slate-600 bg-slate-50 border border-slate-200 px-3 py-1.5 rounded-xl flex items-center gap-2 w-fit">
                            <i class="fi fi-rr-database text-slate-400"></i>
                            <span>Cakupan: <strong>{{ number_format($aggregateInsight['total_desa']) }}</strong> Wilayah Terdaftar</span>
                        </div>
                    </div>

                    <!-- 4 Kotak Metrik Ringkasan Eksekutif -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
                        
                        <!-- Metrik 1: Total Akumulasi -->
                        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-1">
                            <div class="text-xs font-bold text-slate-500 flex items-center justify-between">
                                <span>{{ $aggregateInsight['agg_title'] }}</span>
                                <i class="fi fi-rr-calculator text-slate-400"></i>
                            </div>
                            <div class="text-2xl font-black text-slate-900 tracking-tight font-mono">
                                {{ $aggregateInsight['formatted_total'] }}
                            </div>
                            <div class="text-[11px] text-slate-500">
                                Seluruh {{ strtolower($aggregateInsight['dimension_label']) }}
                            </div>
                        </div>

                        <!-- Metrik 2: Konsentrasi Tertinggi (Top 1) -->
                        <div class="p-4 rounded-xl bg-blue-50/50 border border-blue-200/80 space-y-1">
                            <div class="text-xs font-bold text-blue-800 flex items-center justify-between">
                                <span>Konsentrasi Tertinggi (Top 1)</span>
                                <i class="fi fi-rr-trophy text-blue-600"></i>
                            </div>
                            <div class="text-base font-black text-blue-950 truncate" title="{{ $aggregateInsight['top_1']['name'] ?? '-' }}">
                                {{ $aggregateInsight['top_1']['name'] ?? '-' }}
                            </div>
                            <div class="text-[11px] text-blue-700 flex items-center gap-1.5 font-medium">
                                <strong class="font-mono text-xs">{{ $aggregateInsight['top_1']['formatted_value'] ?? 0 }}</strong>
                                <span>({{ $aggregateInsight['top_1']['percent'] ?? 0 }}% dari total)</span>
                            </div>
                        </div>

                        <!-- Metrik 3: Wilayah Terendah -->
                        <div class="p-4 rounded-xl bg-amber-50/50 border border-amber-200/80 space-y-1">
                            <div class="text-xs font-bold text-amber-800 flex items-center justify-between">
                                <span>Catatan Terendah / Minimum</span>
                                <i class="fi fi-rr-arrow-trend-down text-amber-600"></i>
                            </div>
                            <div class="text-base font-black text-amber-950 truncate" title="{{ $aggregateInsight['bottom_1']['name'] ?? '-' }}">
                                {{ $aggregateInsight['bottom_1']['name'] ?? '-' }}
                            </div>
                            <div class="text-[11px] text-amber-700 font-medium">
                                <strong class="font-mono text-xs">{{ $aggregateInsight['bottom_1']['formatted_value'] ?? 0 }}</strong> unit / jiwa
                            </div>
                        </div>

                        <!-- Metrik 4: Rata-Rata per Wilayah -->
                        <div class="p-4 rounded-xl bg-emerald-50/50 border border-emerald-200/80 space-y-1">
                            <div class="text-xs font-bold text-emerald-800 flex items-center justify-between">
                                <span>Rata-Rata per Wilayah</span>
                                <i class="fi fi-rr-scale text-emerald-600"></i>
                            </div>
                            <div class="text-2xl font-black text-emerald-950 tracking-tight font-mono">
                                {{ $aggregateInsight['formatted_average'] }}
                            </div>
                            <div class="text-[11px] text-emerald-700">
                                Rerata per {{ strtolower($aggregateInsight['dimension_label']) }}
                            </div>
                        </div>

                    </div>

                    <!-- Narasi Analitik (Humanized Narrative Text) -->
                    <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 text-slate-800 space-y-1.5">
                        <div class="text-xs font-bold text-slate-900 flex items-center gap-1.5">
                            <i class="fi fi-rr-quote-right text-slate-500"></i>
                            <span>Catatan Ringkasan Analisis:</span>
                        </div>
                        <p class="text-xs text-slate-700 leading-relaxed font-medium">
                            {{ $aggregateInsight['human_narrative'] }}
                        </p>
                    </div>

                    <!-- Mini Bar Komparasi Sebaran Antar Wilayah -->
                    @if(!empty($aggregateInsight['breakdown']))
                        <div class="space-y-3 pt-2">
                            <div class="text-xs font-bold text-slate-700 flex items-center justify-between">
                                <span class="flex items-center gap-1.5">
                                    <i class="fi fi-rr-bars-progress text-slate-500"></i>
                                    <span>Distribusi Komparasi Antar {{ $aggregateInsight['dimension_label'] }}</span>
                                </span>
                                <span class="text-[11px] text-slate-500 font-normal">Diurutkan berdasarkan kontribusi terbanyak</span>
                            </div>

                            <div class="space-y-2.5">
                                @php
                                    $topValForBar = $aggregateInsight['top_1']['value'] > 0 ? $aggregateInsight['top_1']['value'] : 1;
                                @endphp
                                @foreach(array_slice($aggregateInsight['breakdown'], 0, 8) as $bItem)
                                    @php
                                        $barWidth = round(($bItem['value'] / $topValForBar) * 100);
                                    @endphp
                                    <div class="space-y-1">
                                        <div class="flex items-center justify-between text-xs">
                                            <span class="font-bold text-slate-800">{{ $bItem['name'] }}</span>
                                            <div class="flex items-center gap-2">
                                                <span class="font-mono font-bold text-slate-900">{{ $bItem['formatted_value'] }}</span>
                                                <span class="text-[10px] text-slate-500 font-mono">({{ $bItem['percent'] }}%)</span>
                                            </div>
                                        </div>
                                        <div class="w-full h-2 rounded-full bg-slate-100 overflow-hidden">
                                            <div class="h-full rounded-full transition-all duration-500 {{ $loop->first ? 'bg-blue-600' : 'bg-slate-400' }}" style="width: {{ max(2, $barWidth) }}%"></div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                </div>
            @endif

        </div>
    @endif

</div>
@endsection
