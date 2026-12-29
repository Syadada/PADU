@extends('layouts.app')

@section('title', $moduleInfo['name'] . ' | PADU')

@section('content')
<style>
    .aggregate-selection-layout {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        align-items: start;
        gap: 1.25rem;
    }
    .aggregate-selection-scroll { max-height: 32rem; overflow-y: auto; }
    .aggregate-training-submit {
        background-color: #7c3aed !important;
        color: #fff !important;
        opacity: 1 !important;
        border: 0;
    }
    .aggregate-training-submit:hover { background-color: #6d28d9 !important; }
    @@media (max-width: 767px) {
        .aggregate-selection-layout { grid-template-columns: minmax(0, 1fr); }
    }
</style>
<div class="max-w-7xl mx-auto space-y-6">
    <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <div class="text-xs font-bold uppercase tracking-wide text-blue-700">Pengolahan · Agregat</div>
                <h1 class="mt-2 text-2xl font-black text-slate-900">{{ $moduleInfo['name'] }}</h1>
                <p class="mt-1 text-sm text-slate-500">{{ $moduleInfo['subtitle'] }} · Pilih satu target agregat dan nilai yang dihitung.</p>
            </div>
            <a href="{{ route('dtsen.files') }}" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-bold text-slate-700 hover:bg-slate-50">Muat dataset</a>
        </div>
        <div class="mt-5 rounded-xl bg-blue-50 px-4 py-3 text-sm text-blue-950">
            <span class="font-bold">Dataset aktif</span>
            <span class="ml-2">{{ $activeFile ?: 'Belum ada dataset dimuat' }}</span>
            <p class="mt-1 text-xs text-blue-800">Hasil menunjukkan jumlah baris untuk setiap nilai variabel, dengan pilihan pengelompokan wilayah.</p>
        </div>
    </section>

    <section class="aggregate-selection-layout">
        <form method="POST" action="{{ route('processing.datasets.upload', $module) }}" enctype="multipart/form-data" class="min-w-0 space-y-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            @csrf
            <div>
                <h2 class="font-extrabold text-slate-900">Dataset {{ $moduleInfo['name'] }}</h2>
                <p class="mt-1 text-xs text-slate-500">{{ count($datasets) }} dari {{ $datasetLimit }} dataset tersimpan di modul ini. Bisa unggah beberapa berkas sekaligus.</p>
            </div>
            <input type="file" name="datasets[]" multiple required accept=".csv,.txt,.dbf,.xlsx,.xls,.xlsm,.ods,.parquet,.pq,.json,.jsonl,.ndjson,.tsv,.dat" class="w-full rounded-xl border border-slate-300 p-2 text-xs">
            <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-bold text-white hover:bg-blue-700">Injeksi dan simpan dataset</button>
        </form>

        <section class="min-w-0 space-y-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div>
                <h2 class="font-extrabold text-slate-900">Training metadata {{ $moduleInfo['name'] }}</h2>
                <p class="mt-1 text-xs text-slate-500">{{ count($metadataVersions) }} versi tersimpan · {{ number_format($trainedMetadataCount) }} variabel terpetakan. Tahun versi dibaca dari nama berkas metadata.</p>
            </div>
            <form method="POST" action="{{ route('processing.metadata.train', $module) }}" enctype="multipart/form-data" class="space-y-3">
                @csrf
                <input type="text" name="metadata_name" maxlength="120" placeholder="Awalan nama (opsional), misalnya PODES" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm">
                <input type="file" name="metadata_files[]" multiple required accept=".xlsx,.xls,.ods,.html,.htm,.csv,.json" class="w-full rounded-xl border border-slate-300 p-2 text-xs">
                <p class="text-xs text-slate-500">Pilih maksimal {{ $metadataLimit }} berkas untuk dilatih sekaligus. Metadata lama tetap tersimpan. Contoh nama: <span class="font-mono">podes_metadata_2021.xlsx</span>.</p>
                <button type="submit" class="aggregate-training-submit rounded-lg px-4 py-2 text-sm font-bold">Latih metadata terpilih</button>
            </form>
            @if($metadataVersions)
                <div class="space-y-2">
                    @foreach($metadataVersions as $version)
                        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <form method="POST" action="{{ route('processing.metadata.update', [$module, $version['id']]) }}" enctype="multipart/form-data" class="space-y-2">
                                @csrf
                                @method('PUT')
                                <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_7rem]">
                                    <input type="text" name="name" maxlength="120" required value="{{ $version['name'] ?? 'Metadata' }}" aria-label="Nama metadata" class="min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs">
                                    <input type="number" name="year" min="1900" max="2099" value="{{ $version['year'] ?? '' }}" placeholder="Tahun" aria-label="Tahun metadata" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs">
                                </div>
                                <input type="file" name="metadata_file" accept=".xlsx,.xls,.ods,.html,.htm,.csv,.json" aria-label="Berkas metadata pengganti (opsional)" class="w-full rounded-lg border border-slate-300 bg-white p-2 text-xs">
                                <p class="text-[11px] text-slate-500">Berkas kosong: simpan nama/tahun. Pilih berkas untuk melatih ulang dan mengganti aturan versi ini.</p>
                                <div class="flex flex-wrap gap-2">
                                    <button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-bold text-white hover:bg-blue-700">Perbarui metadata</button>
                                </div>
                            </form>
                            <form method="POST" action="{{ route('processing.metadata.delete', [$module, $version['id']]) }}" onsubmit="return confirm('Hapus versi metadata ini? Aturannya tidak lagi digunakan untuk pemetaan.')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="mt-2 rounded-lg border border-rose-300 bg-white px-3 py-2 text-xs font-bold text-rose-700 hover:bg-rose-50">Hapus</button>
                            </form>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    </section>

    @if($datasets)
        <form method="GET" action="{{ route('processing.aggregate.page', $module) }}" class="rounded-xl border border-slate-200 bg-white p-4">
            <div class="mb-3 flex items-center justify-between gap-3"><h2 class="text-sm font-extrabold text-slate-800">Pilih dataset/tahun untuk dibandingkan</h2><button class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50">Terapkan pilihan</button></div>
            <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                @foreach($datasets as $dataset)
                    <label class="flex cursor-pointer items-start gap-2 rounded-lg border border-slate-200 px-3 py-2 text-xs hover:bg-blue-50">
                        <input type="checkbox" name="dataset_ids[]" value="{{ $dataset['id'] }}" @checked(in_array($dataset['id'], $selectedDatasetIds, true)) class="mt-0.5 accent-blue-600">
                        <span><span class="block font-bold text-slate-800">{{ $dataset['year'] ? 'Tahun ' . $dataset['year'] . ' · ' : '' }}{{ $dataset['name'] }}</span><span class="text-slate-500">{{ number_format($dataset['rows'] ?? 0) }} baris</span></span>
                    </label>
                @endforeach
            </div>
        </form>
        @if($selectedDatasetId)
            <form method="POST" action="{{ route('processing.datasets.delete', [$module, $selectedDatasetId]) }}" onsubmit="return confirm('Hapus dataset ini dari modul {{ $moduleInfo['name'] }}?')">
                @csrf
                @method('DELETE')
                <button class="mt-2 rounded-lg border border-rose-300 px-3 py-2 text-xs font-bold text-rose-700 hover:bg-rose-50">Hapus dataset terpilih</button>
            </form>
        @endif
    @endif

    @if($loadError)
        <div class="rounded-xl border border-rose-300 bg-rose-50 p-4 text-sm text-rose-900">{{ $loadError }}</div>
    @endif

    <form id="aggregate-form" method="POST" class="space-y-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        @csrf
        @foreach($selectedDatasetIds as $datasetId)<input type="hidden" name="dataset_ids[]" value="{{ $datasetId }}">@endforeach
        <input type="hidden" name="value_filters_active" value="1">
        <div class="aggregate-selection-layout">
            <section class="min-w-0">
                <h2 class="text-base font-extrabold text-slate-900">1. Pilih target agregat</h2>
                <p class="mt-1 text-sm text-slate-500">Pilih satu variabel yang ingin dihitung. Contoh: jumlah desa yang memiliki puskesmas.</p>
                <div class="mt-3 rounded-xl border border-slate-200 p-3">
                    <label for="aggregate-target" class="mb-1 block text-xs font-bold text-slate-700">Variabel target</label>
                    <select id="aggregate-target" name="target_variable" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <option value="">-- Pilih target agregat --</option>
                        @foreach($columns as $column)
                            @unless(in_array($column, $regionColumns, true))
                                <option value="{{ $column }}" @selected($targetVariable === $column)>{{ $labels[strtolower($column)] ?? $column }} ({{ $column }})</option>
                            @endunless
                        @endforeach
                    </select>
                </div>
            </section>

            <section class="min-w-0 rounded-xl border border-slate-200 p-4">
                <div class="flex items-start justify-between gap-3">
                    <div><h2 class="text-base font-extrabold text-slate-900">2. Isi variabel</h2><p class="mt-1 text-sm text-slate-500">Pilih nilai yang ikut dihitung. Nilai baru dicentang otomatis.</p></div>
                    <span id="aggregate-values-status" class="shrink-0 text-xs text-slate-500"></span>
                </div>
                <div id="aggregate-value-list" class="aggregate-selection-scroll mt-3 space-y-3 overflow-y-auto pr-1">
                    @foreach($selectedVariables as $variable)
                        <div class="rounded-xl border border-slate-200 p-3">
                            <input type="hidden" name="value_filters[{{ $variable }}][]" value="__padu_values_present__">
                            <h3 class="text-sm font-bold text-slate-900">{{ $labels[strtolower($variable)] ?? $variable }} <span class="font-normal text-slate-400">({{ $variable }})</span></h3>
                            <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                                @forelse($variableValues[$variable] ?? [] as $item)
                                    @php
                                        $checkedValues = $valueFilters[$variable] ?? $valueFilters[strtolower($variable)] ?? [];
                                        $isValueChecked = !$filtersActive || !array_key_exists($variable, $valueFilters) || (is_array($checkedValues) && in_array($item['value'], array_map('strval', $checkedValues), true));
                                    @endphp
                                    <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-2 py-2 text-xs hover:bg-slate-50">
                                        <input type="checkbox" name="value_filters[{{ $variable }}][]" value="{{ $item['value'] }}" @checked($isValueChecked) class="accent-blue-600">
                                        <span class="min-w-0 flex-1 truncate text-slate-800" title="{{ $item['label'] ?? $item['value'] }}">{{ $item['label'] ?? $item['value'] }}</span>
                                        <span class="font-mono text-slate-500">{{ number_format($item['count']) }}</span>
                                    </label>
                                @empty
                                    <p class="text-xs text-slate-500">Tidak ada nilai pada variabel ini.</p>
                                @endforelse
                            </div>
                        </div>
                    @endforeach
                    @unless($selectedVariables)<p class="rounded-lg bg-slate-50 p-4 text-sm text-slate-500">Pilih target agregat di panel kiri untuk memuat nilainya.</p>@endunless
                </div>
            </section>
        </div>

        <section class="border-t border-slate-200 pt-5">
            <h2 class="text-base font-extrabold text-slate-900">3. Cara menghitung</h2>
            <p class="mt-1 text-sm text-slate-500">Nama target ditampilkan pada label hasil. Pilih jumlah baris/desa atau jumlahkan angka jika target berisi nilai hitungan.</p>
            <div class="mt-3 max-w-md">
                <label for="aggregate_method" class="mb-1 block text-xs font-bold text-slate-700">Cara menghitung</label>
                <select id="aggregate_method" name="aggregate_method" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    <option value="count" @selected($aggregateMethod === 'count')>Hitung jumlah baris / desa</option>
                    <option value="sum" @selected($aggregateMethod === 'sum')>Jumlahkan angka pada variabel</option>
                </select>
                <p class="mt-1 text-xs text-slate-500">Gunakan jumlahkan angka untuk kolom berisi banyak fasilitas per desa; nilai bukan angka dianggap 0.</p>
            </div>
            <div class="mt-4 space-y-2">
                <label class="flex cursor-pointer items-start gap-2 text-sm text-slate-700">
                    <input type="hidden" name="include_geography" value="0">
                    <input type="checkbox" name="include_geography" value="1" @checked($includeGeography) class="mt-0.5 accent-blue-600">
                    <span><span class="block font-bold">Tampilkan rincian wilayah</span><span class="text-xs text-slate-500">Tambahkan provinsi, kabupaten/kota, kecamatan, dan desa ke setiap baris. Jika tidak dicentang, hasil diringkas tanpa kolom wilayah.</span></span>
                </label>
            </div>
        </section>

        <section class="border-t border-slate-200 pt-5">
            <h2 class="text-base font-extrabold text-slate-900">4. Tambahkan rincian lain (opsional)</h2>
            <p class="mt-1 text-sm text-slate-500">Kolom wilayah utama sudah ditampilkan otomatis. Pilih maksimal tiga kolom tambahan untuk memecah hasil lebih rinci.</p>
            <select name="group_by[]" multiple size="5" class="mt-3 min-h-32 w-full rounded-xl border border-slate-300 p-2 text-sm">
                @foreach($columns as $column)
                    <option value="{{ $column }}" @selected(in_array($column, $requestedGroups, true))>{{ $labels[strtolower($column)] ?? $column }}</option>
                @endforeach
            </select>
            <span class="mt-1 block text-xs text-slate-500">Tahan Ctrl untuk memilih beberapa kolom tambahan.</span>
        </section>

        <button class="rounded-xl bg-slate-900 px-5 py-2.5 text-sm font-bold text-white hover:bg-slate-700">Hitung agregat</button>
    </form>

    <script>
        (() => {
            const targetPicker = document.getElementById('aggregate-target');
            const valueList = document.getElementById('aggregate-value-list');
            const status = document.getElementById('aggregate-values-status');
            if (!targetPicker || !valueList || !status) return;
            const endpoint = @json(route('processing.aggregate.options', $module));
            const datasetIds = @json($selectedDatasetIds);
            let requestController = null;
            let debounceTimer = null;

            const render = (payload, previousSelections) => {
                valueList.replaceChildren();
                const variable = targetPicker.value;
                if (!variable) {
                    const empty = document.createElement('p'); empty.className = 'rounded-lg bg-slate-50 p-4 text-sm text-slate-500';
                    empty.textContent = 'Pilih target agregat di panel kiri untuk memuat nilainya.'; valueList.append(empty); return;
                }
                const card = document.createElement('div'); card.className = 'rounded-xl border border-slate-200 p-3';
                const sentinel = document.createElement('input'); sentinel.type = 'hidden'; sentinel.name = `value_filters[${variable}][]`; sentinel.value = '__padu_values_present__'; card.append(sentinel);
                const heading = document.createElement('h3'); heading.className = 'text-sm font-bold text-slate-900';
                heading.textContent = `${payload.labels?.[variable.toLowerCase()] || variable} (${variable})`; card.append(heading);
                const grid = document.createElement('div'); grid.className = 'mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2';
                const values = payload.variable_values?.[variable] || [];
                if (!values.length) { const empty = document.createElement('p'); empty.className = 'text-xs text-slate-500'; empty.textContent = 'Tidak ada nilai pada variabel ini.'; grid.append(empty); }
                for (const item of values) {
                    const label = document.createElement('label'); label.className = 'flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-2 py-2 text-xs hover:bg-slate-50';
                    const checkbox = document.createElement('input'); checkbox.type = 'checkbox'; checkbox.name = `value_filters[${variable}][]`; checkbox.value = String(item.value); checkbox.className = 'accent-blue-600';
                    const old = previousSelections.get(variable);
                    checkbox.checked = old ? old.has(checkbox.value) : true;
                    const valueLabel = document.createElement('span'); valueLabel.className = 'min-w-0 flex-1 truncate text-slate-800'; valueLabel.title = item.label || item.value; valueLabel.textContent = item.label || item.value;
                    const count = document.createElement('span'); count.className = 'font-mono text-slate-500'; count.textContent = Number(item.count || 0).toLocaleString();
                    label.append(checkbox, valueLabel, count); grid.append(label);
                }
                card.append(grid); valueList.append(card);
            };

            const updateValues = async () => {
                const previousSelections = new Map();
                for (const input of valueList.querySelectorAll('input[type="checkbox"]')) {
                    const match = input.name.match(/^value_filters\[(.*)\]\[\]$/);
                    if (!match) continue;
                    if (!previousSelections.has(match[1])) previousSelections.set(match[1], new Set());
                    if (input.checked) previousSelections.get(match[1]).add(input.value);
                }
                const variable = targetPicker.value;
                if (!variable) { render({labels: {}, variable_values: {}}, previousSelections); status.textContent = ''; return; }
                if (!datasetIds.length) { status.textContent = 'Pilih dataset dahulu'; return; }
                requestController?.abort(); requestController = new AbortController();
                const query = new URLSearchParams(); datasetIds.forEach(id => query.append('dataset_ids[]', id)); query.append('variables[]', variable);
                status.textContent = 'Memuat nilai…';
                try {
                    const response = await fetch(`${endpoint}?${query.toString()}`, {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, signal: requestController.signal});
                    const payload = await response.json();
                    if (!response.ok) throw new Error(payload.message || 'Nilai gagal dimuat.');
                    render(payload, previousSelections); status.textContent = 'Nilai target dimuat';
                } catch (error) {
                    if (error.name !== 'AbortError') status.textContent = error.message || 'Nilai gagal dimuat.';
                }
            };
            targetPicker.addEventListener('change', () => {
                clearTimeout(debounceTimer); debounceTimer = setTimeout(updateValues, 180);
            });
        })();
    </script>

    <form method="POST" action="{{ route('processing.aggregate', $module) }}">
        @csrf
        @foreach($selectedDatasetIds as $datasetId)<input type="hidden" name="dataset_ids[]" value="{{ $datasetId }}">@endforeach
        @if($targetVariable !== '')<input type="hidden" name="target_variable" value="{{ $targetVariable }}">@endif
        @foreach($requestedGroups as $group)<input type="hidden" name="group_by[]" value="{{ $group }}">@endforeach
        <input type="hidden" name="include_geography" value="{{ $includeGeography ? '1' : '0' }}">
        @if($filtersActive)<input type="hidden" name="value_filters_active" value="1">@endif
        @foreach($valueFilters as $filterVariable => $filterValues)
            @if(is_array($filterValues))
                @foreach($filterValues as $filterValue)
                    @if(is_scalar($filterValue))<input type="hidden" name="value_filters[{{ $filterVariable }}][]" value="{{ $filterValue }}">@endif
                @endforeach
            @endif
        @endforeach
        <input type="hidden" name="aggregate_method" value="{{ $aggregateMethod }}">
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
            <div>
                <h2 class="font-extrabold text-slate-900">Hasil agregat</h2>
                <p class="mt-1 text-xs text-slate-500">{{ number_format($totalRows) }} hasil agregat · Semua baris yang cocok dihitung sesuai data dataset.</p>
            </div>
            <label class="flex items-center gap-2 text-xs text-slate-600">
                Baris per halaman
                <select name="rows_per_page" onchange="this.form.submit()" class="rounded-lg border border-slate-300 px-2 py-1.5 text-sm">
                    @foreach([15, 25, 50, 100] as $pageSize)
                        <option value="{{ $pageSize }}" @selected($rowsPerPage === $pageSize)>{{ $pageSize }} baris</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" name="export_aggregate" value="csv" class="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-bold text-white hover:bg-emerald-700">Unduh CSV semua hasil</button>
        </div>
        @if(!$columns)
            <div class="p-10 text-center text-sm text-slate-500">Belum ada dataset aktif. Muat dataset dari menu Data terlebih dahulu.</div>
        @elseif(!$aggregateRows)
            <div class="p-10 text-center text-sm text-slate-500">Pilih target agregat dan nilai, lalu klik Hitung agregat.</div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50"><tr>
                        <th class="whitespace-nowrap px-4 py-3 text-left font-bold text-slate-700">{{ $targetLabel }}</th>
                        @foreach($groups as $group)
                            <th class="whitespace-nowrap px-4 py-3 text-left font-bold text-slate-700">{{ $labels[strtolower($group)] ?? $group }}</th>
                        @endforeach
                        @foreach($comparisonColumns as $comparisonColumn)
                            <th class="whitespace-nowrap px-4 py-3 text-right font-bold text-slate-700">{{ $comparisonColumn['label'] }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($aggregateRows as $row)
                            <tr class="hover:bg-blue-50/50">
                                <td class="whitespace-nowrap px-4 py-3 text-center font-semibold text-slate-900">{{ $row['value_label'] ?? ($row['value'] ?? '—') }}</td>
                                @foreach($groups as $group)
                                    <td class="whitespace-nowrap px-4 py-3 text-slate-700">{{ $row[$group] ?? '—' }}</td>
                                @endforeach
                                @foreach($comparisonColumns as $comparisonColumn)
                                    @php $amount = (float) ($row[$comparisonColumn['key']] ?? 0); @endphp
                                    <td class="whitespace-nowrap px-4 py-3 text-center font-mono font-bold text-blue-800">{{ $aggregateMethod === 'sum' ? number_format($amount, $amount == (int) $amount ? 0 : 2) : number_format((int) $amount) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($truncated)
                <p class="border-t border-slate-100 px-5 py-3 text-xs text-amber-700">Hasil dibatasi 15.000 kombinasi. Pilih nilai atau tingkat wilayah yang lebih spesifik.</p>
            @endif
            <div class="flex items-center justify-between gap-3 border-t border-slate-200 px-5 py-3 text-xs text-slate-600">
                <span>Halaman {{ $currentPage }} dari {{ $totalPages }}</span>
                <div class="flex gap-2">
                    <button type="submit" name="page" value="{{ max(1, $currentPage - 1) }}" @disabled($currentPage <= 1) class="rounded-lg border border-slate-300 px-3 py-1.5 font-bold text-slate-700 disabled:cursor-not-allowed disabled:opacity-40">Sebelumnya</button>
                    <button type="submit" name="page" value="{{ min($totalPages, $currentPage + 1) }}" @disabled($currentPage >= $totalPages) class="rounded-lg border border-slate-300 px-3 py-1.5 font-bold text-slate-700 disabled:cursor-not-allowed disabled:opacity-40">Berikutnya</button>
                </div>
            </div>
        @endif
        </section>
    </form>
</div>
@endsection
