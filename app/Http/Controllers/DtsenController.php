<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Individu;
use App\Models\Keluarga;
use App\Models\Demographic;
use App\Services\DtsenImportService;
use App\Services\DataQualityCheckService;
use App\Services\DatasetImportJob;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DtsenController extends Controller
{
    // Increase this integer to raise the number of separately stored datasets per aggregate module.
    private const MAX_AGGREGATE_DATASETS = 15;
    private const MAX_AGGREGATE_METADATA = 5;

    private static function aggregateModuleDirectory(string $module): string
    {
        abort_unless(in_array($module, ['podes', 'sakernas', 'susenas'], true), 404);
        return storage_path('app/aggregate-data/' . $module);
    }

    private static function aggregateDatasetRegistry(string $module): array
    {
        $path = self::aggregateModuleDirectory($module) . DIRECTORY_SEPARATOR . 'datasets.json';
        if (!is_file($path)) return ['active_id' => null, 'datasets' => []];
        $data = json_decode(file_get_contents($path), true);
        return is_array($data) && is_array($data['datasets'] ?? null)
            ? $data : ['active_id' => null, 'datasets' => []];
    }

    private static function saveAggregateDatasetRegistry(string $module, array $registry): void
    {
        $directory = self::aggregateModuleDirectory($module);
        \Illuminate\Support\Facades\File::ensureDirectoryExists($directory);
        $path = $directory . DIRECTORY_SEPARATOR . 'datasets.json';
        $temporary = $path . '.tmp';
        $json = json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json, LOCK_EX) === false || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Daftar dataset modul gagal disimpan.');
        }
    }

    private static function aggregateMetadataVersionId(array $version): string
    {
        if (!empty($version['id']) && is_string($version['id'])) return $version['id'];
        return 'legacy-' . substr(hash('sha256', json_encode($version, JSON_UNESCAPED_UNICODE) ?: ''), 0, 40);
    }

    private static function aggregateMetadataVersions(string $module): array
    {
        $directory = self::aggregateModuleDirectory($module);
        $path = $directory . DIRECTORY_SEPARATOR . 'metadata_catalog.json';
        $catalog = is_file($path) ? json_decode(file_get_contents($path), true) : null;
        $versions = is_array($catalog['versions'] ?? null) ? $catalog['versions'] : [];
        if (!$versions) {
            $legacyPath = $directory . DIRECTORY_SEPARATOR . 'metadata.json';
            $legacy = is_file($legacyPath) ? json_decode(file_get_contents($legacyPath), true) : null;
            if (is_array($legacy) && is_array($legacy['rules'] ?? null)) $versions[] = $legacy;
        }
        foreach ($versions as &$version) {
            if (is_array($version) && empty($version['id'])) $version['id'] = self::aggregateMetadataVersionId($version);
        }
        unset($version);
        return $versions;
    }

    private static function saveAggregateMetadataVersions(string $module, array $versions): void
    {
        $directory = self::aggregateModuleDirectory($module);
        \Illuminate\Support\Facades\File::ensureDirectoryExists($directory);
        $path = $directory . DIRECTORY_SEPARATOR . 'metadata_catalog.json';
        $temporary = $path . '.tmp';
        $json = json_encode(['versions' => array_values($versions)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json, LOCK_EX) === false || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('Katalog metadata gagal disimpan.');
        }
    }

    private static function aggregateRegionLabelHints(string $module): array
    {
        $hints = array_change_key_case(self::getAllOfficialVariables(), CASE_LOWER);
        $catalogPath = self::aggregateModuleDirectory($module) . DIRECTORY_SEPARATOR . 'metadata_catalog.json';
        $catalog = is_file($catalogPath) ? json_decode(file_get_contents($catalogPath), true) : null;
        $versions = is_array($catalog['versions'] ?? null) ? $catalog['versions'] : [];
        if (!$versions) {
            $legacyPath = self::aggregateModuleDirectory($module) . DIRECTORY_SEPARATOR . 'metadata.json';
            $legacy = is_file($legacyPath) ? json_decode(file_get_contents($legacyPath), true) : null;
            if (is_array($legacy)) $versions[] = $legacy;
        }
        foreach ($versions as $version) {
            foreach (($version['rules']['datasets'] ?? []) as $datasetRules) {
                foreach (($datasetRules['variables'] ?? []) as $variable) {
                    $key = strtolower((string) ($variable['key'] ?? ''));
                    if (!$key || empty($variable['label'])) continue;
                    $hints[$key] = (string) $variable['label'];
                    foreach ($variable['raw_aliases'] ?? [] as $alias) $hints[strtolower((string) $alias)] = (string) $variable['label'];
                }
            }
        }
        return $hints;
    }

    public function uploadAggregateDatasets(Request $request, string $module)
    {
        $request->validate([
            'datasets' => ['required', 'array', 'min:1', 'max:' . self::MAX_AGGREGATE_DATASETS],
            'datasets.*' => ['required', 'file', 'max:512000'],
        ]);
        $files = $request->file('datasets', []);
        $registry = self::aggregateDatasetRegistry($module);
        if (count($registry['datasets']) + count($files) > self::MAX_AGGREGATE_DATASETS) {
            return back()->with('error', 'Modul ini sudah berisi ' . count($registry['datasets']) .
                ' dataset. Hapus arsip dataset lama sebelum menambah berkas. Batas per modul: ' . self::MAX_AGGREGATE_DATASETS . '.');
        }

        $python = $this->getPythonBinary();
        if (!$python) return back()->with('error', 'Python dengan DuckDB belum tersedia di perangkat ini.');
        $extensionAllowlist = ['csv', 'txt', 'dbf', 'xlsx', 'xls', 'xlsm', 'ods', 'parquet', 'pq', 'json', 'jsonl', 'ndjson', 'tsv', 'dat'];
        $created = [];
        $errors = [];
        set_time_limit(0);
        foreach ($files as $file) {
            $extension = strtolower($file->getClientOriginalExtension());
            if (!in_array($extension, $extensionAllowlist, true)) {
                $errors[] = $file->getClientOriginalName() . ': format berkas tidak didukung.';
                continue;
            }
            $id = (string) \Illuminate\Support\Str::uuid();
            $folder = self::aggregateModuleDirectory($module) . DIRECTORY_SEPARATOR . 'datasets' . DIRECTORY_SEPARATOR . $id;
            \Illuminate\Support\Facades\File::ensureDirectoryExists($folder);
            $storedFile = $file->move($folder, 'source.' . $extension);
            $sourcePath = $storedFile->getPathname();
            $pythonPath = trim($python, '"');
            $process = new \Symfony\Component\Process\Process([
                $pythonPath, base_path('scratch/fast_import.py'), $sourcePath,
                $folder . DIRECTORY_SEPARATOR . 'module.sqlite', $file->getClientOriginalName(),
            ], base_path());
            $process->setTimeout(null);
            $process->run();
            $output = $process->getOutput() . $process->getErrorOutput();
            if (!$process->isSuccessful() || !str_contains($output, '[DUCKDB_READY]') || !is_file($folder . DIRECTORY_SEPARATOR . 'dataset.duckdb')) {
                $errors[] = $file->getClientOriginalName() . ': ' . mb_substr(trim($output) ?: 'impor DuckDB gagal.', 0, 500);
                \Illuminate\Support\Facades\File::deleteDirectory($folder);
                continue;
            }
            $rows = preg_match('/\[SUCCESS\] Impor\s+([0-9.,]+)\s+baris/', $output, $match)
                ? (int) str_replace([',', '.'], '', $match[1]) : 0;
            $originalName = $file->getClientOriginalName();
            preg_match('/(?:19|20)\d{2}/', $originalName, $yearMatch);
            $registry['datasets'][$id] = [
                'id' => $id,
                'name' => $originalName,
                'year' => $yearMatch[0] ?? null,
                'rows' => $rows,
                'size' => (int) $storedFile->getSize(),
                'database' => $folder . DIRECTORY_SEPARATOR . 'dataset.duckdb',
                'created_at' => now()->toIso8601String(),
            ];
            $registry['active_id'] = $id;
            $created[] = $file->getClientOriginalName() . ' (' . number_format($rows) . ' baris)';
        }
        self::saveAggregateDatasetRegistry($module, $registry);
        if (!$created) return back()->with('error', implode(' | ', $errors) ?: 'Tidak ada dataset yang berhasil diinjeksi.');
        $message = count($created) . ' dataset berhasil disimpan untuk modul ' . strtoupper($module) . ': ' . implode(', ', $created) . '.';
        if ($errors) $message .= ' Berkas gagal: ' . implode(' | ', $errors);
        return redirect()->route('processing.aggregate.page', $module)->with('success', $message);
    }

    public function trainAggregateMetadata(Request $request, string $module)
    {
        $request->validate([
            'metadata_files' => ['required', 'array', 'min:1', 'max:' . self::MAX_AGGREGATE_METADATA],
            'metadata_files.*' => ['required', 'file', 'max:51200'],
            'metadata_name' => ['nullable', 'string', 'max:120'],
        ]);
        try {
            $versions = self::aggregateMetadataVersions($module);
            $files = $request->file('metadata_files', []);
            $trained = [];
            foreach ($files as $file) {
                $original = $file->getClientOriginalName();
                $titlePrefix = trim((string) $request->input('metadata_name'));
                $title = $titlePrefix ? $titlePrefix . ' · ' . $original : $original;
                $result = \App\Services\BastMetadataQualityService::trainFromUploadedExcel($file, $title);
                if (empty($result['success'])) return back()->with('error', $original . ': ' . ($result['message'] ?? 'Training metadata gagal.'));
                preg_match('/(?:19|20)\d{2}/', $original, $yearMatch);
                $versions[] = [
                    'id' => (string) \Illuminate\Support\Str::uuid(), 'name' => $title,
                    'year' => $yearMatch[0] ?? null, 'trained_at' => now()->toIso8601String(),
                    'rules' => $result['rules'],
                ];
                $trained[] = number_format((int) ($result['total_variables'] ?? 0));
            }
            self::saveAggregateMetadataVersions($module, $versions);
            return redirect()->route('processing.aggregate.page', $module)
                ->with('success', count($trained) . ' metadata berhasil dilatih untuk modul ' . strtoupper($module) . '.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Training metadata gagal: ' . $e->getMessage());
        }
    }

    public function updateAggregateMetadata(Request $request, string $module, string $metadata)
    {
        abort_unless(\Illuminate\Support\Str::isUuid($metadata) || preg_match('/^legacy-[a-f0-9]{40}$/', $metadata), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'year' => ['nullable', 'regex:/^(19|20)\\d{2}$/'],
            'metadata_file' => ['nullable', 'file', 'max:51200', 'mimes:xlsx,xls,ods,html,htm,csv,json'],
        ]);
        try {
            $versions = self::aggregateMetadataVersions($module);
            foreach ($versions as &$version) {
                if (!is_array($version) || self::aggregateMetadataVersionId($version) !== $metadata) continue;
                $version['id'] = $metadata;
                $version['name'] = trim($data['name']);
                $version['year'] = trim((string) ($data['year'] ?? '')) ?: null;
                if ($request->hasFile('metadata_file')) {
                    $trained = \App\Services\BastMetadataQualityService::trainFromUploadedExcel(
                        $request->file('metadata_file'), $version['name']
                    );
                    if (empty($trained['success'])) {
                        unset($version);
                        return back()->with('error', $trained['message'] ?? 'Metadata pengganti gagal dilatih.');
                    }
                    $version['rules'] = $trained['rules'];
                    $version['trained_at'] = now()->toIso8601String();
                }
                unset($version);
                self::saveAggregateMetadataVersions($module, $versions);
                return redirect()->route('processing.aggregate.page', $module)->with('success', 'Metadata berhasil diperbarui.');
            }
            unset($version);
            return back()->with('error', 'Versi metadata tidak ditemukan.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Metadata gagal diperbarui: ' . $e->getMessage());
        }
    }

    public function deleteAggregateMetadata(string $module, string $metadata)
    {
        abort_unless(\Illuminate\Support\Str::isUuid($metadata) || preg_match('/^legacy-[a-f0-9]{40}$/', $metadata), 404);
        try {
            $versions = self::aggregateMetadataVersions($module);
            $remaining = array_values(array_filter($versions, fn ($version) =>
                !is_array($version) || self::aggregateMetadataVersionId($version) !== $metadata));
            if (count($remaining) === count($versions)) return back()->with('error', 'Versi metadata tidak ditemukan.');
            self::saveAggregateMetadataVersions($module, $remaining);
            return redirect()->route('processing.aggregate.page', $module)->with('success', 'Versi metadata berhasil dihapus.');
        } catch (\Throwable $e) {
            return back()->with('error', 'Metadata gagal dihapus: ' . $e->getMessage());
        }
    }

    public function deleteAggregateDataset(string $module, string $dataset)
    {
        abort_unless(\Illuminate\Support\Str::isUuid($dataset), 404);
        $registry = self::aggregateDatasetRegistry($module);
        if (!isset($registry['datasets'][$dataset])) {
            return back()->with('error', 'Dataset modul tidak ditemukan.');
        }
        unset($registry['datasets'][$dataset]);
        if (($registry['active_id'] ?? null) === $dataset) {
            $registry['active_id'] = array_key_last($registry['datasets']);
        }
        \Illuminate\Support\Facades\File::deleteDirectory(
            self::aggregateModuleDirectory($module) . DIRECTORY_SEPARATOR . 'datasets' . DIRECTORY_SEPARATOR . $dataset
        );
        self::saveAggregateDatasetRegistry($module, $registry);
        return redirect()->route('processing.aggregate.page', $module)->with('success', 'Dataset berhasil dihapus dari modul.');
    }

    /**
     * Set Data Anggota Keluarga / Individu (48 Variabel Resmi BPS-Bappenas DTSEN 2026)
     */
    public static function getOfficialIndividuVariables()
    {
        return [
            'nomor_induk_kependudukan' => '1. Nomor Induk Kependudukan (NIK)',
            'nomor_kartu_keluarga' => '2. Nomor Kartu Keluarga (KK)',
            'nama' => '3. Nama Lengkap',
            'tanggal_lahir' => '4. Tanggal Lahir',
            'jenis_kelamin' => '5. Jenis Kelamin',
            'status_hubungan_keluarga' => '6. Status Hubungan Keluarga',
            'pbi_nasional' => '7. PBI Nasional (Individu)',
            'pbi_pemda' => '8. PBI Pemda (Individu)',
            'status_kawin' => '9. Status Kawin',
            'partisipasi_sekolah' => '10. Partisipasi Sekolah',
            'jenjang_tertinggi_yang_diduduki' => '11. Jenjang Tertinggi Diduduki',
            'kelas_tertinggi_yang_diduduki' => '12. Kelas Tertinggi Diduduki',
            'ijazah_tertinggi_yang_dimiliki' => '13. Ijazah Tertinggi Dimiliki',
            'status_bekerja' => '14. Status Bekerja',
            'lapangan_usaha_dari_pekerjaan_utama' => '15. Lapangan Usaha Pekerjaan Utama',
            'status_dalam_pekerjaan_utama' => '16. Status Dalam Pekerjaan Utama',
            'kepemilikan_usaha' => '17. Kepemilikan Usaha',
            'jumlah_usaha' => '18. Jumlah Usaha',
            'lapangan_usaha_dari_usaha_utama' => '19. Lapangan Usaha Usaha Utama',
            'jumlah_pekerja_yang_dibayar_dari_usaha_utama' => '20. Jumlah Pekerja Dibayar',
            'jumlah_pekerja_yang_tidak_dibayar_dari_usaha_utama' => '21. Jumlah Pekerja Tidak Dibayar',
            'omzet_usaha_utama' => '22. Omzet Usaha Utama',
            'kondisi_gizi' => '23. Kondisi Gizi (Wasting/Stunting)',
            'penglihatan' => '24. Disabilitas Penglihatan',
            'pendengaran' => '25. Disabilitas Pendengaran',
            'berjalan_atau_naik_tangga' => '26. Disabilitas Berjalan / Naik Tangga',
            'menggunakan_tangan_jari' => '27. Disabilitas Menggunakan Tangan / Jari',
            'belajar_kemampuan_intelektual' => '28. Disabilitas Intelektual',
            'pengendalian_perilaku' => '29. Disabilitas Pengendalian Perilaku',
            'berbicara_komunikasi' => '30. Disabilitas Berbicara / Komunikasi',
            'mengurus_diri' => '31. Disabilitas Mengurus Diri',
            'mengingat_berkonsentrasi' => '32. Disabilitas Mengingat / Konsentrasi',
            'kesedihan_depresi' => '33. Disabilitas Kesedihan / Depresi',
            'penyakit_kronis' => '34. Penyakit Kronis',
            'kode_provinsi_ktp' => '35. Kode Provinsi (KTP)',
            'provinsi_ktp' => '36. Provinsi (KTP)',
            'kode_kabupaten_kota_ktp' => '37. Kode Kabupaten/Kota (KTP)',
            'kabupaten_kota_ktp' => '38. Kabupaten/Kota (KTP)',
            'kode_kecamatan_ktp' => '39. Kode Kecamatan (KTP)',
            'kecamatan_ktp' => '40. Kecamatan (KTP)',
            'kode_kelurahan_desa_ktp' => '41. Kode Kelurahan/Desa (KTP)',
            'kelurahan_desa_ktp' => '42. Kelurahan/Desa (KTP)',
            'rt_ktp' => '43. RT (KTP)',
            'rw_ktp' => '44. RW (KTP)',
            'dusun_ktp' => '45. Dusun (KTP)',
            'alamat_ktp' => '46. Alamat (KTP)',
            'pekerjaan_ktp' => '47. Pekerjaan (KTP)',
            'pendidikan_akhir_ktp' => '48. Pendidikan Akhir (KTP)',
        ];
    }

    /**
     * Set Data Keluarga (52 Variabel Resmi BPS-Bappenas DTSEN 2026)
     */
    public static function getOfficialKeluargaVariables()
    {
        return [
            'kode_provinsi' => '1. Kode Provinsi (Keluarga)',
            'provinsi' => '2. Provinsi (Keluarga)',
            'kode_kabupaten_kota' => '3. Kode Kabupaten/Kota (Keluarga)',
            'kabupaten_kota' => '4. Kabupaten/Kota (Keluarga)',
            'kode_kecamatan' => '5. Kode Kecamatan (Keluarga)',
            'kecamatan' => '6. Kecamatan (Keluarga)',
            'kode_kelurahan_desa' => '7. Kode Kelurahan/Desa (Keluarga)',
            'kelurahan_desa' => '8. Kelurahan/Desa (Keluarga)',
            'alamat' => '9. Alamat (Keluarga)',
            'status_pemerintahan_desa' => '10. Status Pemerintahan Desa/Kelurahan',
            'nomor_kartu_keluarga_kel' => '11. Nomor Kartu Keluarga (Keluarga)',
            'jumlah_anggota_keluarga' => '11. Jumlah Anggota Keluarga',
            'nama_anggota_keluarga' => '12. Nama Anggota Keluarga',
            'desil_nasional' => '13. Desil Nasional (Keluarga)',
            'pbi_nasional_keluarga' => '14. PBI Nasional (Keluarga)',
            'pbi_pemda_keluarga' => '15. PBI Pemda (Keluarga)',
            'id_pelanggan_pln' => '16. ID Pelanggan PLN',
            'status_kepemilikan_rumah' => '17. Status Kepemilikan Rumah',
            'jenis_lantai_terluas' => '18. Jenis Lantai Terluas',
            'luas_lantai' => '19. Luas Lantai (m2)',
            'jenis_dinding_terluas' => '20. Jenis Dinding Terluas',
            'jenis_atap_terluas' => '21. Jenis Atap Terluas',
            'sumber_air_minum_utama' => '22. Sumber Air Minum Utama',
            'sumber_penerangan_utama' => '23. Sumber Penerangan Utama',
            'daya_terpasang' => '24. Daya Terpasang',
            'bahan_bakar_utama_memasak' => '25. Bahan Bakar Utama Memasak',
            'fasilitas_bab' => '26. Fasilitas BAB',
            'jenis_kloset' => '27. Jenis Kloset',
            'pembuangan_akhir_tinja' => '28. Pembuangan Akhir Tinja',
            'kepemilikan_aset' => '29. Kepemilikan Aset',
            'aset_bergerak_tabung_gas' => '30. Aset Tabung Gas (>=5.5kg)',
            'aset_bergerak_lemari_es' => '31. Aset Lemari Es / Kulkas',
            'aset_bergerak_ac' => '32. Aset AC',
            'aset_bergerak_pemanas_air' => '33. Aset Pemanas Air',
            'aset_bergerak_telepon_rumah' => '34. Aset Telepon Rumah',
            'aset_bergerak_tv_datar' => '35. Aset TV Datar',
            'aset_bergerak_emas_perhiasan' => '36. Aset Emas Perhiasan',
            'aset_bergerak_komputer_laptop_tablet' => '37. Aset Komputer / Laptop / Tablet',
            'aset_bergerak_sepeda_motor' => '38. Aset Sepeda Motor',
            'aset_bergerak_sepeda' => '39. Aset Sepeda',
            'aset_bergerak_mobil' => '40. Aset Mobil',
            'aset_bergerak_perahu' => '41. Aset Perahu',
            'aset_bergerak_kapal_perahu_motor' => '42. Aset Kapal / Perahu Motor',
            'aset_bergerak_smartphone' => '43. Aset Smartphone',
            'aset_tidak_bergerak_lahan_lainnya' => '44. Aset Lahan Lainnya',
            'aset_tidak_bergerak_rumah_lainnya' => '45. Aset Rumah Lainnya',
            'jumlah_ternak_sapi' => '46. Jumlah Ternak Sapi',
            'jumlah_ternak_kerbau' => '47. Jumlah Ternak Kerbau',
            'jumlah_ternak_kuda' => '48. Jumlah Ternak Kuda',
            'jumlah_ternak_babi' => '49. Jumlah Ternak Babi',
            'jumlah_ternak_kambing_domba' => '50. Jumlah Ternak Kambing / Domba',
            'desil_provinsi' => '51. Desil Provinsi (Keluarga)',
            'desil_kabupaten_kota' => '52. Desil Kabupaten/Kota (Keluarga)',
        ];
    }

    /**
     * Master Kamus Variabel Resmi (48 Variabel Individu + 52 Variabel Keluarga DTSEN 2026 BPS-Bappenas)
     */
    public static function getAllOfficialVariables()
    {
        $base = array_merge(
            ['quality_status' => 'QC Status (Quality Check)'],
            self::getOfficialIndividuVariables(),
            self::getOfficialKeluargaVariables(),
            [
                'gaji_bulanan' => 'Gaji Bulanan (Rp)',
                'gaji' => 'Gaji (Rp)',
                'usia' => 'Usia (Tahun)',
            ]
        );

        $regLabels = \App\Services\MetadataTranslatorService::getRegisteredLabels();
        if (!empty($regLabels)) {
            $base = array_merge($base, $regLabels);
        }

        $activeMetadataLabels = \App\Services\MetadataTranslatorService::getActiveVariableLabels();
        if (!empty($activeMetadataLabels)) {
            $base = array_merge($base, $activeMetadataLabels);
        }

        // Prefer official codebook labels over dataset-inferred placeholder labels.
        $podesDict = \App\Services\MetadataTranslatorService::getPodesDictionary();
        if (!empty($podesDict['flat_labels'])) {
            foreach ($podesDict['flat_labels'] as $key => $label) {
                $base[$key] = \App\Services\MetadataTranslatorService::getPodesLabel((string) $key) ?? $label;
            }
        }

        $uploadedLabels = \App\Services\MetadataTranslatorService::getUploadedMetadataLabels();
        if (!empty($uploadedLabels)) $base = array_merge($base, $uploadedLabels);

        $manualLabels = \App\Services\MetadataTranslatorService::getManuallyMappedLabels();
        if (!empty($manualLabels)) $base = array_merge($base, $manualLabels);

        return $base;
    }

    /**
     * Halaman Utama Dashboard DTSEN 2026 Analytics & Multi-Checkbox Dynamic Data Table
     */
    public function getSharedAnalyticsData(Request $request)
    {
        $isDataTable = $request->routeIs('dtsen.data', 'dtsen.index') || $request->is('dtsen');
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        \Illuminate\Support\Facades\Log::info('[DTSEN CONTROLLER] Index loaded', [
            'url' => $request->fullUrl(),
            'query_params' => $request->all(),
        ]);

        $search = trim($request->input('search', ''));
        $searchBy = trim($request->input('search_by', 'all'));
        $bulkSearch = trim($request->input('bulk_search', ''));
        $bulkField = trim($request->input('bulk_field', 'nik'));
        $desil = $request->input('desil', 'semua');
        $qualityStatus = $request->input('quality_status', 'semua');
        $jenisKelamin = $request->input('jenis_kelamin', 'semua');
        $pendidikan = $request->input('pendidikan', 'semua');
        $statusBekerja = $request->input('status_bekerja', 'semua');
        $statusKawin = $request->input('status_kawin', 'semua');
        $filterCol = $request->input('filter_col', '');
        $filterVal = $request->input('filter_val', '');

        // Catat Log Aktivitas jika ada Filter / Pencarian Aktif yang Diterapkan Pengguna
        $isAuditPage = $request->routeIs('dtsen.audit') || str_contains($request->path(), 'audit');

        $activeFilterSummaries = [];
        if (!empty($search)) $activeFilterSummaries[] = "Pencarian NIK/Nama: '{$search}'";
        // Di halaman audit, status QC default 'error' adalah bawaan modul, bukan filter eksplisit pengguna
        if ($qualityStatus !== 'semua' && !($isAuditPage && $qualityStatus === 'error')) {
            $activeFilterSummaries[] = "Status QC: {$qualityStatus}";
        }
        if ($desil !== 'semua') $activeFilterSummaries[] = "Desil: {$desil}";
        if ($jenisKelamin !== 'semua') $activeFilterSummaries[] = "Jenis Kelamin: {$jenisKelamin}";
        if ($pendidikan !== 'semua') $activeFilterSummaries[] = "Pendidikan: {$pendidikan}";
        if ($statusBekerja !== 'semua') $activeFilterSummaries[] = "Status Bekerja: {$statusBekerja}";
        if ($statusKawin !== 'semua') $activeFilterSummaries[] = "Status Kawin: {$statusKawin}";
        if ($request->input('salary_search')) $activeFilterSummaries[] = "Filter Gaji Nama: '" . $request->input('salary_search') . "'";
        if ($request->input('kpi_var') && $request->input('kpi_var') !== 'gaji_bulanan') {
            $activeFilterSummaries[] = "Target Variabel KPI: " . $request->input('kpi_var');
        }

        // Catat Log Transaksi ke berkas .txt di folder logs-transaksi/
        if (!empty($activeFilterSummaries) && $request->hasAny(['search', 'filter_col', 'salary_search', 'desil', 'jenis_kelamin', 'pendidikan', 'status_bekerja', 'status_kawin', 'quality_status', 'kecamatan', 'kabupaten', 'provinsi'])) {
            self::logActivity('INFO', 'Penerapan Filter Data: ' . implode(' | ', $activeFilterSummaries));

            $filterDetails = [];
            if (!empty($search)) $filterDetails['kata_kunci'] = $search;
            if ($qualityStatus !== 'semua') $filterDetails['status_qc'] = $qualityStatus;
            if ($desil !== 'semua') $filterDetails['desil'] = $desil;
            if ($jenisKelamin !== 'semua') $filterDetails['jenis_kelamin'] = $jenisKelamin;
            if ($pendidikan !== 'semua') $filterDetails['pendidikan'] = $pendidikan;
            if ($statusBekerja !== 'semua') $filterDetails['status_bekerja'] = $statusBekerja;
            if ($statusKawin !== 'semua') $filterDetails['status_kawin'] = $statusKawin;
            if ($filterCol && $filterVal) $filterDetails[$filterCol] = $filterVal;

            \App\Services\TransactionLogger::record(
                'PENCARIAN_FILTER',
                'Pencarian data dengan filter: ' . implode(' | ', $activeFilterSummaries),
                $filterDetails
            );

            if (function_exists('gc_collect_cycles')) {
                gc_collect_cycles();
            }
        }

        // Scan folder src-dtsen di root folder project dengan verifikasi integritas SHA-256 & deteksi duplikat
        $srcDtsenDir = base_path('src-dtsen');
        if (!file_exists($srcDtsenDir)) {
            @mkdir($srcDtsenDir, 0777, true);
        }

        $allIndividuDict = self::getOfficialIndividuVariables();
        $allKeluargaDict = self::getOfficialKeluargaVariables();
        $srcDtsenFiles = \App\Services\DatasetIntegrityService::scanFolderWithIntegrity($srcDtsenDir, $allIndividuDict, $allKeluargaDict);

        $page = (int)$request->input('page', 1);
        $perPage = (int)$request->input('per_page', 15);
        if ($perPage < 5) $perPage = 15;
        if ($perPage > 1000) $perPage = 500;
        $isSalaryRoute = $request->routeIs('dtsen.salary') || str_contains($request->path(), 'dtsen/salary');
        $defaultOrder = $isSalaryRoute ? 'gaji_desc' : 'id_desc';
        $orderBy = $request->input('order_by', $request->input('salary_sort', $defaultOrder));
        $effectiveSearch = $search ?: $request->input('salary_search', '');
        $queryFilters = $request->except(['page', 'per_page', 'order_by', 'salary_sort', 'kpi_var']);
        $datasetPath = database_path('dataset.duckdb');
        $datasetRevision = is_file($datasetPath)
            ? (string) filemtime($datasetPath) . '-' . (string) filesize($datasetPath)
            : 'missing';
        $searchColumnsCacheKey = 'dtsen.search-columns.' . hash('sha256', json_encode([
            'dataset' => $datasetRevision,
            'search' => mb_strtolower(trim($effectiveSearch)),
            'search_by' => $searchBy,
            'filters' => $queryFilters,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $cachedSearchColumns = $effectiveSearch !== ''
            ? \Illuminate\Support\Facades\Cache::get($searchColumnsCacheKey)
            : null;
        $summaryKey = null;
        $cachedSummary = null;
        if ($isDataTable) {
            $rulesDir = storage_path('app/bast_metadata');
            $ruleFiles = array_merge(glob($rulesDir . '/*.json') ?: [], glob($rulesDir . '/versions/*.json') ?: []);
            $ruleRevision = [];
            foreach ($ruleFiles as $path) $ruleRevision[$path] = [filemtime($path), filesize($path)];
            $summaryKey = 'dtsen.qc-summary.v1.' . hash('sha256', json_encode([$datasetRevision, $ruleRevision]));
            $cachedSummary = \Illuminate\Support\Facades\Cache::get($summaryKey);
        }

        // Execute Page Query via Pure DuckDB High-Speed Engine
        $duckPageData = $this->runDuckDbQuery('page_data', [
            'page' => $page,
            'per_page' => $perPage,
            'search' => $effectiveSearch,
            'search_by' => $searchBy,
            'bulk_search' => $bulkSearch,
            'bulk_field' => $bulkField,
            'quality_status' => $qualityStatus,
            'order_by' => $orderBy,
            'filters' => $request->all(),
            'matched_columns_cache' => is_array($cachedSearchColumns) ? $cachedSearchColumns : null,
            'defer_summary' => $isDataTable && (!$request->boolean('full_qc') || $cachedSummary !== null),
        ]);
        $duckReadError = $duckPageData === null && is_file($datasetPath) && filesize($datasetPath) > 0;
        $duckPageData ??= [
            'total_system_rows' => 0,
            'filtered_total' => 0,
            'page' => $page,
            'per_page' => $perPage,
            'items' => [],
            'stats' => ['total_rows' => 0, 'total_kk' => 0, 'valid_count' => 0, 'warning_count' => 0, 'critical_count' => 0, 'multi_error_count' => 0, 'error_count' => 0],
            'issue_items' => []
        ];
        if ($summaryKey && !empty($duckPageData['summary_cacheable'])) {
            if (empty($duckPageData['summary_deferred'])) {
                \Illuminate\Support\Facades\Cache::forever($summaryKey, array_intersect_key($duckPageData,
                    array_flip(['stats', 'missing_values', 'metadata_qc'])));
            } elseif ($cachedSummary) {
                $duckPageData = array_merge($duckPageData, $cachedSummary, ['summary_deferred' => false]);
            }
        }
        if ($effectiveSearch !== '' && is_array($duckPageData['matched_columns'] ?? null)) {
            \Illuminate\Support\Facades\Cache::put($searchColumnsCacheKey, $duckPageData['matched_columns'], now()->addHours(6));
        }

        $nlqInfo = $duckPageData['nlq_info'] ?? null;
        $aggregateInsight = $duckPageData['aggregate_insight'] ?? null;
        $totalSystemRows = (int)($duckPageData['total_system_rows'] ?? 0);

        $activeDatasetFile = null;
        if ($totalSystemRows > 0) {
            // 1. Baca metadata persisten dari active_dataset.json
            $activeMetaFile = database_path('active_dataset.json');
            if (file_exists($activeMetaFile)) {
                $metaJson = @json_decode(file_get_contents($activeMetaFile), true);
                if (!empty($metaJson['active_dataset_file'])) {
                    $activeDatasetFile = $metaJson['active_dataset_file'];
                }
            }

            // 2. Baca dari Cache atau Session jika metadata JSON belum ada
            if (empty($activeDatasetFile)) {
                $activeDatasetFile = session('active_dataset_file') 
                    ?? \Illuminate\Support\Facades\Cache::get('active_dataset_file') 
                    ?? session('uploaded_file_metrics.original_name');
            }

            // 3. Validasi Konsistensi Baris: Jangan izinkan file kecil (misal BAST xlsx) menandai 1 juta baris data!
            $needsResync = false;
            if (!empty($activeDatasetFile)) {
                $sName = strtolower($activeDatasetFile);
                if ($totalSystemRows >= 900000 && $totalSystemRows <= 1100000 && !str_contains($sName, '1_juta') && !str_contains($sName, '1juta') && !str_contains($sName, '1m')) {
                    $needsResync = true;
                } elseif ($totalSystemRows >= 12000000 && !str_contains($sName, '13_juta') && !str_contains($sName, '13juta') && !str_contains($sName, '13m')) {
                    $needsResync = true;
                } elseif ($totalSystemRows >= 45000 && $totalSystemRows <= 55000 && !str_contains($sName, '50k')) {
                    $needsResync = true;
                } elseif ($totalSystemRows <= 600 && (str_contains($sName, '1_juta') || str_contains($sName, '13_juta') || str_contains($sName, '50k'))) {
                    $needsResync = true;
                }
            } else {
                $needsResync = true;
            }

            if ($needsResync && !empty($srcDtsenFiles)) {
                foreach ($srcDtsenFiles as $sf) {
                    $sName = strtolower($sf['name']);
                    if ($totalSystemRows >= 900000 && $totalSystemRows <= 1100000 && (str_contains($sName, '1_juta') || str_contains($sName, '1juta') || str_contains($sName, '1m'))) {
                        $activeDatasetFile = $sf['name'];
                        break;
                    } elseif ($totalSystemRows >= 12000000 && (str_contains($sName, '13_juta') || str_contains($sName, '13juta') || str_contains($sName, '13m'))) {
                        $activeDatasetFile = $sf['name'];
                        break;
                    } elseif ($totalSystemRows >= 45000 && $totalSystemRows <= 55000 && str_contains($sName, '50k')) {
                        $activeDatasetFile = $sf['name'];
                        break;
                    } elseif ($totalSystemRows <= 600 && str_contains($sName, '500')) {
                        $activeDatasetFile = $sf['name'];
                        break;
                    }
                }
            }

            // Simpan sinkronisasi agar seluruh request konsisten
            if (!empty($activeDatasetFile)) {
                session(['active_dataset_file' => $activeDatasetFile]);
                \Illuminate\Support\Facades\Cache::forever('active_dataset_file', $activeDatasetFile);
                @file_put_contents(database_path('active_dataset.json'), json_encode([
                    'active_dataset_file' => $activeDatasetFile,
                    'total_rows' => $totalSystemRows,
                    'synced_at' => date('Y-m-d H:i:s')
                ]));
            }
        }

        if ($totalSystemRows === 0) {
            $activeColumnsMap = [];
            $untrainedColumns = [];
        } else {
            $masterDict = self::getAllOfficialVariables();
            $duckDbCols = $duckPageData['db_columns'] ?? session('uploaded_headers', []);
            if (empty($duckDbCols) && !empty($duckPageData['items'][0])) {
                $duckDbCols = array_keys((array)$duckPageData['items'][0]);
            }

            // Exclude system internal, alias, and companion columns from raw list
            $systemAliases = [
                'id', 'created_at', 'updated_at', 'extra_attributes', 'quality_status', 'quality_issues', 
                'nik', 'no_kk', 'kk', 'nama_lengkap', 'gaji', 'desil', 'umur',
                'provinsi_nama', 'kabupaten_nama', 'kecamatan_nama', 'kelurahan_nama', 'desa_nama',
                'nama_provinsi', 'nama_kabupaten', 'nama_kecamatan', 'nama_desa', 'nama_kelurahan',
                'prov_nama', 'kab_nama', 'kec_nama', 'des_nama',
                'kd_prov_nama', 'kd_kab_nama', 'kd_kec_nama', 'kd_desa_nama'
            ];
            $activeColumnsMap = [];
            $untrainedColumns = [];
            $formatVariableTitle = function ($label, string $key): string {
                $label = trim((string)$label);
                $rawCode = strtoupper($key);
                $codeLabels = [
                    'provinsi' => 'Kode Provinsi',
                    'kabupaten_kota' => 'Kode Kabupaten/Kota',
                    'kecamatan' => 'Kode Kecamatan',
                    'kelurahan_desa' => 'Kode Kelurahan/Desa',
                ];
                if (isset($codeLabels[$key])) {
                    return $codeLabels[$key] . ' (' . $rawCode . ')';
                }
                $label = preg_replace('/\\s*\\(' . preg_quote($rawCode, '/') . '\\)\\s*$/i', '', $label);
                if ($label === '' || preg_match('/^[a-z]{1,6}[0-9]{2,}[a-z0-9_]*$/i', $label)) {
                    $resolved = \App\Services\MetadataTranslatorService::getVariableLabel($key);
                    $label = $resolved !== null
                        ? trim(preg_replace('/\\s*\\(' . preg_quote($rawCode, '/') . '\\)\\s*$/i', '', $resolved))
                        : 'Variabel belum dipetakan';
                }
                return $label . ' (' . $rawCode . ')';
            };

            if (!empty($duckDbCols)) {
                foreach ($duckDbCols as $k => $v) {
                    $colKey = is_int($k) ? strtolower(trim((string)$v)) : strtolower(trim((string)$k));
                    if (empty($colKey) || in_array($colKey, $systemAliases)) {
                        continue;
                    }
                    if (isset($masterDict[$colKey])) {
                        $activeColumnsMap[$colKey] = $formatVariableTitle($masterDict[$colKey], $colKey);
                    } else {
                        $metadataLabel = \App\Services\MetadataTranslatorService::getVariableLabel($colKey);
                        if ($metadataLabel !== null && trim($metadataLabel) !== '') {
                            $activeColumnsMap[$colKey] = $formatVariableTitle($metadataLabel, $colKey);
                        } else {
                            $label = (is_string($v) && !is_numeric($k) && !empty($v)) ? $v : ucwords(str_replace(['_', '-'], ' ', $colKey));
                            if (preg_match('/^[a-z]{1,6}[0-9]{2,}[a-z0-9_]*$/i', $colKey)) {
                                $label = 'Variabel belum dipetakan';
                            }
                            $activeColumnsMap[$colKey] = $formatVariableTitle($label ?: "Kolom", $colKey);
                            // Variabel belum terdaftar di kamus resmi BAST/PODES (perlu dilatih)
                            $untrainedColumns[$colKey] = $activeColumnsMap[$colKey];
                        }
                    }
                }
            }

            if (!empty($untrainedColumns)) {
                $sampleResponse = $this->runDuckDbQuery('column_samples', [
                    'columns' => array_slice(array_keys($untrainedColumns), 0, 50),
                    'sample_limit' => 6,
                ]);
                $sampleMap = $sampleResponse['sample_map'] ?? [];
                foreach ($untrainedColumns as $key => $label) {
                    $untrainedColumns[$key] = [
                        'label' => $label,
                        'samples' => array_map([$this, 'maskUnknownVariableSample'], $sampleMap[$key] ?? []),
                    ];
                }
            }

            if (empty($activeColumnsMap)) {
                $activeColumnsMap = $masterDict;
            }
        }

        // Evaluasi Lingkup Set Data yang Aktif (PODES vs Individu vs Keluarga vs Gabungan Keduanya)
        $podesDictData = \App\Services\MetadataTranslatorService::getPodesDictionary();
        $podesVars = $podesDictData['variables'] ?? [];

        $matchedPodesActive = 0;
        foreach ($activeColumnsMap as $colK => $colTitle) {
            $cLower = strtolower($colK);
            if (isset($podesVars[$cLower]) || preg_match('/^r[0-9]+/i', $cLower)) {
                $matchedPodesActive++;
            }
        }

        $isPodesDataset = ($matchedPodesActive >= 2);
        $podesCategoryGroups = [];

        $matchedIndividuActive = 0;
        $matchedKeluargaActive = 0;
        $activeIndividuCols = [];
        $activeKeluargaCols = [];
        $activeExtraCols = [];

        if ($isPodesDataset) {
            $activeDatasetScope = 'podes';
            $activeDatasetScopeLabel = 'Set Potensi Desa (PODES BPS)';
            $activeDatasetScopeBadge = 'bg-teal-50 text-teal-700 border-teal-200';
            $activeDatasetScopeIcon = 'fi fi-rr-building';
            $activeDatasetScopeDesc = 'Dataset aktif memuat survei Potensi Desa (PODES) BPS - Mencakup data geografi, sarana prasarana, pemerintahan, dan fasilitas desa.';

            $blockMetaMap = [
                'Blok I: Keterangan Tempat / Geografi' => ['icon' => 'fi fi-rr-map-marker', 'color' => 'wilayah', 'title' => 'Blok I: Keterangan Geografi & Wilayah Desa'],
                'Blok III: Kependudukan & Pemerintahan' => ['icon' => 'fi fi-rr-building', 'color' => 'pemerintahan', 'title' => 'Blok III: Pemerintahan Desa, Aparatur & SLS'],
                'Blok IV: Perumahan & Lingkungan Hidup' => ['icon' => 'fi fi-rr-home', 'color' => 'infrastruktur', 'title' => 'Blok IV: Perumahan & Lingkungan Hidup'],
                'Blok V: Bencana Alam & Mitigasi' => ['icon' => 'fi fi-rr-shield-exclamation', 'color' => 'bencana_ekonomi', 'title' => 'Blok V: Bencana Alam & Mitigasi'],
                'Blok VI: Pendidikan & Kesehatan' => ['icon' => 'fi fi-rr-graduation-cap', 'color' => 'sosial_agama', 'title' => 'Blok VI: Pendidikan & Kesehatan'],
                'Blok VII: Sosial Budaya' => ['icon' => 'fi fi-rr-users-alt', 'color' => 'sosial_agama', 'title' => 'Blok VII: Sosial Budaya'],
                'Blok VIII: Agama, Tempat Ibadah & Olahraga' => ['icon' => 'fi fi-rr-heart', 'color' => 'sosial_agama', 'title' => 'Blok VIII: Agama, Tempat Ibadah & Olahraga'],
                'Blok IX: Pertanian & Penggunaan Lahan' => ['icon' => 'fi fi-rr-leaf', 'color' => 'infrastruktur', 'title' => 'Blok IX: Pertanian & Penggunaan Lahan'],
                'Blok X: Angkutan, Komunikasi & Informasi' => ['icon' => 'fi fi-rr-signal-alt-2', 'color' => 'infrastruktur', 'title' => 'Blok X: Angkutan, Komunikasi & Informasi'],
                'Blok XII: Keamanan & Kamtibmas' => ['icon' => 'fi fi-rr-shield-check', 'color' => 'bencana_ekonomi', 'title' => 'Blok XII: Keamanan & Kamtibmas'],
                'Blok XIII: Konflik & Perkelahian Massal' => ['icon' => 'fi fi-rr-triangle-warning', 'color' => 'bencana_ekonomi', 'title' => 'Blok XIII: Konflik & Perkelahian Massal'],
                'Blok XIV: Keuangan & Aset Desa' => ['icon' => 'fi fi-rr-coins', 'color' => 'wilayah', 'title' => 'Blok XIV: Keuangan & Aset Desa'],
                'Blok XV: Aparatur Pemerintah Desa' => ['icon' => 'fi fi-rr-user-tie', 'color' => 'pemerintahan', 'title' => 'Blok XV: Aparatur Pemerintah Desa'],
                'Blok XVI: Keterangan Tambahan' => ['icon' => 'fi fi-rr-document-signed', 'color' => 'lainnya', 'title' => 'Blok XVI: Keterangan Tambahan'],
            ];

            foreach ($blockMetaMap as $bName => $bMeta) {
                $podesCategoryGroups[$bName] = [
                    'title' => $bMeta['title'],
                    'icon' => $bMeta['icon'],
                    'color_key' => $bMeta['color'],
                    'cols' => []
                ];
            }
            $podesCategoryGroups['lainnya'] = [
                'title' => 'Variabel Survei PODES Tambahan',
                'icon' => 'fi fi-rr-boxes',
                'color_key' => 'lainnya',
                'cols' => []
            ];

            foreach ($activeColumnsMap as $colK => $colTitle) {
                $cLower = strtolower($colK);
                $assignedBlock = null;

                if (in_array($cLower, ['provinsi', 'kabupaten_kota', 'kecamatan', 'kelurahan_desa', 'r101', 'r101n', 'r102', 'r102n', 'r103', 'r103n', 'r104', 'r104n', 'r105', 'status_daerah', 'alamat']) || (str_starts_with($cLower, 'r10') && !str_starts_with($cLower, 'r100'))) {
                    $assignedBlock = 'Blok I: Keterangan Tempat / Geografi';
                } elseif (in_array($cLower, ['status_pemerintahan_desa', 'r301'])) {
                    $assignedBlock = 'Blok III: Kependudukan & Pemerintahan';
                } elseif (isset($podesVars[$cLower]['block']) && isset($podesCategoryGroups[$podesVars[$cLower]['block']])) {
                    $assignedBlock = $podesVars[$cLower]['block'];
                } elseif (str_starts_with($cLower, 'r3')) {
                    $assignedBlock = 'Blok III: Kependudukan & Pemerintahan';
                } elseif (str_starts_with($cLower, 'r4')) {
                    $assignedBlock = 'Blok IV: Perumahan & Lingkungan Hidup';
                } elseif (str_starts_with($cLower, 'r5')) {
                    $assignedBlock = 'Blok IV: Perumahan & Lingkungan Hidup';
                } elseif (str_starts_with($cLower, 'r6')) {
                    $assignedBlock = 'Blok V: Bencana Alam & Mitigasi';
                } elseif (str_starts_with($cLower, 'r7')) {
                    $assignedBlock = 'Blok VI: Pendidikan & Kesehatan';
                } elseif (str_starts_with($cLower, 'r8')) {
                    $assignedBlock = 'Blok VIII: Agama, Tempat Ibadah & Olahraga';
                } elseif (str_starts_with($cLower, 'r9') || str_starts_with($cLower, 'r10')) {
                    $assignedBlock = 'Blok X: Angkutan, Komunikasi & Informasi';
                }

                if ($assignedBlock && isset($podesCategoryGroups[$assignedBlock])) {
                    $podesCategoryGroups[$assignedBlock]['cols'][$colK] = $colTitle;
                } else {
                    $podesCategoryGroups['lainnya']['cols'][$colK] = $colTitle;
                }
            }
        } else {
            foreach ($activeColumnsMap as $colK => $colTitle) {
                $norm = DtsenImportService::normalizeHeaderKey($colK)['key'];
                if ($colK === 'alamat' || $norm === 'alamat') {
                    $matchedKeluargaActive++;
                    $activeKeluargaCols[$colK] = $colTitle;
                } elseif (isset($allIndividuDict[$norm]) || isset($allIndividuDict[$colK])) {
                    $matchedIndividuActive++;
                    $activeIndividuCols[$colK] = $colTitle;
                } elseif (isset($allKeluargaDict[$norm]) || isset($allKeluargaDict[$colK])) {
                    $matchedKeluargaActive++;
                    $activeKeluargaCols[$colK] = $colTitle;
                } else {
                    $activeExtraCols[$colK] = $colTitle;
                }
            }

            if ($matchedIndividuActive > 0 && $matchedKeluargaActive > 0) {
                $activeDatasetScope = 'gabungan';
                $activeDatasetScopeLabel = 'Set Terpadu (Keduanya)';
                $activeDatasetScopeBadge = 'bg-indigo-50 text-indigo-700 border-indigo-200';
                $activeDatasetScopeIcon = 'fi fi-rr-apps';
                $activeDatasetScopeDesc = 'Dataset aktif memuat kombinasi data Anggota Keluarga (Individu) dan Rumah Tangga (Keluarga).';
            } elseif ($matchedIndividuActive > 0 && $matchedKeluargaActive === 0) {
                $activeDatasetScope = 'individu';
                $activeDatasetScopeLabel = 'Set Anggota Keluarga (Individu)';
                $activeDatasetScopeBadge = 'bg-blue-50 text-blue-700 border-blue-200';
                $activeDatasetScopeIcon = 'fi fi-rr-user';
                $activeDatasetScopeDesc = 'Dataset aktif berfokus pada data Anggota Keluarga / Individu (NIK, Nama, Pekerjaan, Gaji, dll.).';
            } elseif ($matchedIndividuActive === 0 && $matchedKeluargaActive > 0) {
                $activeDatasetScope = 'keluarga';
                $activeDatasetScopeLabel = 'Set Rumah Tangga (Keluarga)';
                $activeDatasetScopeBadge = 'bg-emerald-50 text-emerald-700 border-emerald-200';
                $activeDatasetScopeIcon = 'fi fi-rr-home';
                $activeDatasetScopeDesc = 'Dataset aktif berfokus pada data Rumah Tangga / Keluarga (No. KK, Desil, Alamat, Fasilitas Hunian, dll.).';
            } else {
                $activeDatasetScope = 'kustom';
                $activeDatasetScopeLabel = 'Set Data Kustom';
                $activeDatasetScopeBadge = 'bg-slate-100 text-slate-700 border-slate-300';
                $activeDatasetScopeIcon = 'fi fi-rr-document';
                $activeDatasetScopeDesc = 'Dataset aktif memuat variabel kustom.';
            }
        }

        // Scan folder src-export di root folder project
        $srcExportDir = base_path('src-export');
        if (!file_exists($srcExportDir)) {
            @mkdir($srcExportDir, 0777, true);
        }

        $srcExportFiles = [];
        if (file_exists($srcExportDir) && is_dir($srcExportDir)) {
            $files = array_diff(scandir($srcExportDir), ['.', '..', '.gitkeep', '.DS_Store']);
            foreach ($files as $fName) {
                $fPath = $srcExportDir . DIRECTORY_SEPARATOR . $fName;
                if (is_file($fPath)) {
                    $ext = strtolower(pathinfo($fName, PATHINFO_EXTENSION));
                    $size = filesize($fPath);
                    $srcExportFiles[] = [
                        'name' => $fName,
                        'full_path' => $fPath,
                        'relative_path' => 'src-export/' . $fName,
                        'extension' => $ext,
                        'size' => $size,
                        'size_formatted' => DtsenImportService::formatBytes($size),
                        'modified_at' => date('d/m/Y H:i', filemtime($fPath)),
                    ];
                }
            }
        }

        $totalRows = (int)($duckPageData['stats']['total_rows'] ?? $totalSystemRows);
        $totalKk = (int)($duckPageData['stats']['total_kk'] ?? 0);
        $validCount = (int)($duckPageData['stats']['valid_count'] ?? 0);
        $warningCount = (int)($duckPageData['stats']['warning_count'] ?? 0);
        $criticalCount = (int)($duckPageData['stats']['critical_count'] ?? 0);
        $multiErrorCount = (int)($duckPageData['stats']['multi_error_count'] ?? 0);
        $errorCount = $criticalCount + $warningCount;

        // Map items to stdClass objects with masked NIK & Nama
        $items = collect($duckPageData['items'] ?? [])->map(function($item) {
            $obj = (object)$item;
            $nik = (string)($item['nomor_induk_kependudukan'] ?? $item['nik'] ?? '');
            $nama = (string)($item['nama'] ?? $item['nama_lengkap'] ?? '');
            $kk = (string)($item['nomor_kartu_keluarga'] ?? $item['no_kk'] ?? $item['kk'] ?? '');
            $obj->masked_nik = strlen($nik) >= 8 ? (substr($nik, 0, 4) . '********' . substr($nik, -4)) : '****************';
            $obj->masked_nama = strlen($nama) >= 2 ? (substr($nama, 0, 2) . str_repeat('*', max(1, strlen($nama) - 2))) : '***';
            $obj->masked_kk = strlen($kk) >= 8 ? (substr($kk, 0, 4) . '********' . substr($kk, -4)) : '****************';
            
            $issues = $item['quality_issues'] ?? [];
            if (is_string($issues)) {
                $issues = json_decode($issues, true) ?: [$issues];
            }
            $obj->quality_issues = self::formatMissingIssues($issues ?: []);
            return $obj;
        });

        $filteredTotal = (int)($duckPageData['filtered_total'] ?? 0);

        $records = new \Illuminate\Pagination\LengthAwarePaginator(
            $items,
            $filteredTotal,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );
        $records->fragment('tabel-data');

        // Saat pencarian teks aktif, tampilkan kolom yang benar-benar membantu
        // menjelaskan hasil: kolom yang namanya atau nilainya cocok dengan kueri.
        // Nama tetap menjadi kolom jangkar agar hasil individu mudah dikenali.
        $focusColumns = array_values(array_intersect(
            array_map('strtolower', $duckPageData['matched_columns'] ?? []), array_keys($activeColumnsMap)
        ));
        $filterColumns = array_values(array_intersect(
            array_map('strtolower', $duckPageData['filter_columns'] ?? []), array_keys($activeColumnsMap)
        ));
        $autoFocusColumns = $effectiveSearch !== '' || !empty($filterColumns);
        if ($effectiveSearch === '') {
            $focusColumns = $filterColumns;
        }
        if ($effectiveSearch !== '' && $items->isNotEmpty()) {
            $focusTerms = preg_split('/[^\pL\pN]+/u', mb_strtolower($effectiveSearch), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $focusStopWords = [
                'dan', 'yang', 'di', 'ke', 'dari', 'pada', 'untuk', 'dengan', 'atau', 'ada',
                'cari', 'carikan', 'tampilkan', 'lihat', 'data', 'penduduk', 'orang', 'warga',
                'status', 'wilayah', 'daerah', 'provinsi', 'kabupaten', 'kota', 'kecamatan',
                'desa', 'kelurahan', 'tolong', 'saya', 'mau', 'ingin', 'semua', 'saja',
            ];
            $focusTerms = array_values(array_unique(array_filter($focusTerms, function ($term) use ($focusStopWords) {
                return mb_strlen($term) >= 3 && !in_array($term, $focusStopWords, true);
            })));

            foreach ($activeColumnsMap as $colKey => $colLabel) {
                $columnText = mb_strtolower($colKey . ' ' . $colLabel);
                $matchesQuery = false;
                foreach ($focusTerms as $term) {
                    if (str_contains($columnText, $term)) {
                        $matchesQuery = true;
                        break;
                    }
                }

                if (!$matchesQuery) {
                    foreach ($items as $item) {
                        $value = $item->{$colKey} ?? null;
                        if (!is_scalar($value) || $value === '') {
                            continue;
                        }
                        $valueText = mb_strtolower((string) $value);
                        foreach ($focusTerms as $term) {
                            if (str_contains($valueText, $term)) {
                                $matchesQuery = true;
                                break 2;
                            }
                        }
                    }
                }

                if ($matchesQuery && !in_array($colKey, $focusColumns, true)) {
                    $focusColumns[] = $colKey;
                }
            }
        }
        if (empty($focusColumns) && $effectiveSearch === '') {
            $focusColumns = $aggregateInsight['focus_columns'] ?? [];
        }

        // Audit Trail Error List
        $issueRecords = collect($duckPageData['issue_items'] ?? [])->map(function($item) {
            $obj = (object)$item;
            $nik = (string)($item['nomor_induk_kependudukan'] ?? $item['nik'] ?? ($obj->nomor_induk_kependudukan ?? ($obj->nik ?? '')));
            $nama = (string)($item['nama'] ?? $item['nama_lengkap'] ?? ($obj->nama ?? ($obj->nama_lengkap ?? '')));
            $obj->nama = $nama;
            $obj->nomor_induk_kependudukan = $nik;
            $obj->masked_nik = strlen($nik) >= 8 ? (substr($nik, 0, 4) . '********' . substr($nik, -4)) : ($nik ?: '****************');
            $obj->masked_nama = strlen($nama) >= 2 ? (substr($nama, 0, 2) . str_repeat('*', max(1, strlen($nama) - 2))) : ($nama ?: '***');
            $obj->id = $obj->id ?? ($nik ?: rand(1000, 9999));
            $issues = $item['quality_issues'] ?? [];
            if (is_string($issues)) {
                $issues = json_decode($issues, true) ?: [$issues];
            }
            $obj->quality_issues = self::formatMissingIssues($issues ?: []);
            return $obj;
        });

        // Filterable columns
        $importFilterableColumns = collect($activeColumnsMap)->reject(function($label, $key) {
            return in_array($key, [
                'nomor_induk_kependudukan',
                'nomor_kartu_keluarga',
                'id_pelanggan_pln',
                'gaji_bulanan',
                'gaji',
                'id',
                'created_at',
                'updated_at'
            ]);
        })->toArray();

        $hasJenisKelamin = array_key_exists('jenis_kelamin', $activeColumnsMap) || array_key_exists('gender', $activeColumnsMap) || array_key_exists('jk', $activeColumnsMap);
        $hasPendidikan = array_key_exists('pendidikan', $activeColumnsMap) || array_key_exists('ijazah_tertinggi_yang_dimiliki', $activeColumnsMap) || array_key_exists('jenjang_tertinggi_yang_diduduki', $activeColumnsMap) || array_key_exists('pendidikan_terakhir', $activeColumnsMap);
        $hasDesil = array_key_exists('desil_nasional', $activeColumnsMap) || array_key_exists('desil', $activeColumnsMap);
        $hasStatusBekerja = array_key_exists('status_bekerja', $activeColumnsMap) || array_key_exists('pekerjaan', $activeColumnsMap) || array_key_exists('status_kerja', $activeColumnsMap);
        $hasStatusKawin = array_key_exists('status_kawin', $activeColumnsMap) || array_key_exists('status_pernikahan', $activeColumnsMap);
        $hasSalaryColumn = array_key_exists('gaji_bulanan', $activeColumnsMap) || array_key_exists('gaji', $activeColumnsMap);

        // Distinct values for filter dropdowns
        $suggestionKey = 'dtsen.suggestions.v2.' . hash('sha256', $datasetRevision . json_encode(array_keys($activeColumnsMap)));
        $importColumnDistinctValues = \Illuminate\Support\Facades\Cache::remember($suggestionKey, now()->addDay(), function () use ($activeColumnsMap) {
            $result = $this->runDuckDbQuery('distinct_values', [
                'columns' => array_keys($activeColumnsMap), 'sample_values' => true,
            ]);
            return $result['distinct_map'] ?? [];
        });

        // KPI Metrik via DuckDB
        $isKpiRoute = $request->routeIs('dtsen.kpi') || str_contains($request->path(), 'dtsen/kpi');
        $defaultKpiVar = $isKpiRoute 
            ? (array_key_exists('usia', $activeColumnsMap) ? 'usia' : (array_key_exists('umur', $activeColumnsMap) ? 'umur' : (array_key_exists('desil_nasional', $activeColumnsMap) ? 'desil_nasional' : (array_key_exists('desil', $activeColumnsMap) ? 'desil' : 'gaji_bulanan'))))
            : (array_key_exists('gaji_bulanan', $activeColumnsMap) ? 'gaji_bulanan' : (array_key_exists('gaji', $activeColumnsMap) ? 'gaji' : array_key_first($activeColumnsMap)));

        $kpiTargetVar = $request->input('kpi_var', $defaultKpiVar);
        if (!isset($activeColumnsMap[$kpiTargetVar]) && !empty($activeColumnsMap)) {
            $kpiTargetVar = array_key_first($activeColumnsMap);
        }

        $kpiCacheKey = 'dtsen.kpi.' . hash('sha256', json_encode([
            'dataset' => $datasetRevision,
            'variable' => $kpiTargetVar,
            'search' => $effectiveSearch,
            'quality_status' => $qualityStatus,
            'filters' => $queryFilters,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $duckKpi = $isDataTable ? [] : \Illuminate\Support\Facades\Cache::remember($kpiCacheKey, now()->addSeconds(45), function () use ($kpiTargetVar, $effectiveSearch, $qualityStatus, $request) {
            return $this->runDuckDbQuery('kpi_metrics', [
                'kpi_var' => $kpiTargetVar,
                'search' => $effectiveSearch,
                'quality_status' => $qualityStatus,
                'filters' => $request->all()
            ]);
        });

        $gajiMax = (float)($duckKpi['max'] ?? 0);
        $gajiMin = (float)($duckKpi['min'] ?? 0);
        $gajiAvg = round((float)($duckKpi['avg'] ?? 0), 2);
        $gajiSum = (float)($duckKpi['sum'] ?? 0);
        $gajiCount = (int)($duckKpi['count'] ?? 0);

        $kpiMax = $gajiMax;
        $kpiMin = $gajiMin;
        $kpiAvg = $gajiAvg;
        $kpiSum = $gajiSum;

        $mapRecordWithMasking = function($item) {
            $obj = (object)$item;
            $nik = (string)($item['nomor_induk_kependudukan'] ?? $item['nik'] ?? ($obj->nomor_induk_kependudukan ?? ($obj->nik ?? '')));
            $nama = (string)($item['nama'] ?? $item['nama_lengkap'] ?? ($obj->nama ?? ($obj->nama_lengkap ?? '')));
            $obj->nama = $nama;
            $obj->nomor_induk_kependudukan = $nik;
            $obj->masked_nik = strlen($nik) >= 8 ? (substr($nik, 0, 4) . '********' . substr($nik, -4)) : ($nik ?: '****************');
            $obj->masked_nama = strlen($nama) >= 2 ? (substr($nama, 0, 2) . str_repeat('*', max(1, strlen($nama) - 2))) : ($nama ?: '***');
            $obj->id = $obj->id ?? ($nik ?: rand(1000, 9999));
            $obj->val = $item['val'] ?? ($obj->val ?? null);
            return $obj;
        };

        $top5Records = collect($duckKpi['top5'] ?? [])->map($mapRecordWithMasking);
        $bottom5Records = collect($duckKpi['bot5'] ?? [])->map($mapRecordWithMasking);
        $gajiMaxSubjek = $top5Records->first() ?: null;
        $gajiMinSubjek = $bottom5Records->first() ?: null;
        $isSalaryFallback = ($gajiCount === 0);

        // Demographics Processing
        $demographics = $duckKpi['demographics'] ?? [];
        $genderList = $demographics['gender'] ?? [];
        $genderLaki = 0;
        $genderPerempuan = 0;
        foreach ($genderList as $g) {
            $gn = strtolower($g['name'] ?? '');
            if (str_contains($gn, 'laki') || $gn === 'l' || $gn === 'pria') {
                $genderLaki += (int)($g['count'] ?? 0);
            } elseif (str_contains($gn, 'perempuan') || $gn === 'p' || $gn === 'wanita') {
                $genderPerempuan += (int)($g['count'] ?? 0);
            }
        }
        $totalGender = $genderLaki + $genderPerempuan;
        $genderRatio = $totalGender > 0 ? (round(($genderLaki / $totalGender) * 100, 1) . '% L : ' . round(($genderPerempuan / $totalGender) * 100, 1) . '% P') : '50% : 50%';

        $empList = $demographics['employment'] ?? [];
        $empBekerja = 0;
        $empTotal = 0;
        foreach ($empList as $e) {
            $en = strtolower($e['name'] ?? '');
            $cnt = (int)($e['count'] ?? 0);
            $empTotal += $cnt;
            if ($en === 'ya' || str_contains($en, 'bekerja') || str_contains($en, 'kerja') || str_contains($en, 'buruh') || str_contains($en, 'pns') || str_contains($en, 'wiraswasta') || str_contains($en, 'karyawan')) {
                $empBekerja += $cnt;
            }
        }
        $empRate = $empTotal > 0 ? (round(($empBekerja / $empTotal) * 100, 1) . '%') : '33.3%';

        $demographics['gender_laki'] = $genderLaki;
        $demographics['gender_perempuan'] = $genderPerempuan;
        $demographics['gender_ratio'] = $genderRatio;
        $demographics['employment_bekerja'] = $empBekerja;
        $demographics['employment_total'] = $empTotal;
        $demographics['employment_rate'] = $empRate;

        $salaryFilterCol = $request->input('salary_filter_col');
        $salaryFilterVal = $request->input('salary_filter_val');

        $missingValues = [];
        foreach ($duckPageData['missing_values'] ?? [] as $finding) {
            $key = $finding['column'];
            $missingValues[] = [
                'column' => $key,
                'label' => \App\Services\MetadataTranslatorService::getVariableLabel($key)
                    ?? ($activeColumnsMap[$key] ?? ucwords(str_replace('_', ' ', $key))),
                'count' => (int)$finding['count'],
            ];
        }
        usort($missingValues, fn($a, $b) => $b['count'] <=> $a['count']);
        $metadataQc = $duckPageData['metadata_qc'] ?? [];
        $qcCoverage = $metadataQc['coverage'] ?? [];
        $unruledLabels = [];
        foreach ($qcCoverage['without_rules'] ?? [] as $key) {
            $unruledLabels[] = \App\Services\MetadataTranslatorService::getVariableLabel($key)
                ?? ($activeColumnsMap[$key] ?? $key);
        }
        $qcFindings = [];
        foreach ($metadataQc['findings'] ?? [] as $finding) {
            $key = $finding['column'];
            $qcFindings[] = [
                'column' => $key,
                'label' => \App\Services\MetadataTranslatorService::getVariableLabel($key)
                    ?? ($finding['label'] ?? $key),
                'count' => (int)$finding['count'],
            ];
        }
        usort($qcFindings, fn($a, $b) => $b['count'] <=> $a['count']);

        $allIndividuDict = self::getOfficialIndividuVariables();
        $allKeluargaDict = self::getOfficialKeluargaVariables();

        $officialIndividuVars = array_intersect_key($allIndividuDict, $activeColumnsMap);
        $officialKeluargaVars = array_intersect_key($allKeluargaDict, $activeColumnsMap);

        $summaryDeferred = !empty($duckPageData['summary_deferred']);
        $viewData = compact(
            'duckReadError',
            'summaryDeferred',
            'records',
            'totalRows',
            'demographics',
            'totalSystemRows',
            'totalKk',
            'validCount',
            'warningCount',
            'criticalCount',
            'multiErrorCount',
            'errorCount',
            'issueRecords',
            'search',
            'searchBy',
            'nlqInfo',
            'aggregateInsight',
            'missingValues',
            'metadataQc',
            'qcCoverage',
            'qcFindings',
            'unruledLabels',
            'focusColumns',
            'autoFocusColumns',
            'bulkSearch',
            'bulkField',
            'perPage',
            'orderBy',
            'desil',
            'qualityStatus',
            'jenisKelamin',
            'pendidikan',
            'statusBekerja',
            'statusKawin',
            'filterCol',
            'filterVal',
            'activeColumnsMap',
            'officialIndividuVars',
            'officialKeluargaVars',
            'kpiTargetVar',
            'kpiMax',
            'kpiMin',
            'kpiAvg',
            'kpiSum',
            'top5Records',
            'bottom5Records',
            'gajiCount',
            'gajiMax',
            'gajiMin',
            'gajiAvg',
            'gajiSum',
            'gajiMaxSubjek',
            'gajiMinSubjek',
            'isSalaryFallback',
            'importFilterableColumns',
            'importColumnDistinctValues',
            'salaryFilterCol',
            'salaryFilterVal',
            'hasJenisKelamin',
            'hasPendidikan',
            'hasDesil',
            'hasStatusBekerja',
            'hasStatusKawin',
            'hasSalaryColumn',
            'srcDtsenFiles',
            'srcExportFiles',
            'filteredTotal',
            'activeDatasetFile',
            'activeDatasetScope',
            'activeDatasetScopeLabel',
            'activeDatasetScopeBadge',
            'activeDatasetScopeIcon',
            'activeDatasetScopeDesc',
            'activeIndividuCols',
            'activeKeluargaCols',
            'activeExtraCols',
            'isPodesDataset',
            'podesCategoryGroups',
            'untrainedColumns'
        );

        return $viewData;
    }

    /**
     * Halaman 1: Tabel Master Data (58 Variabel DTSEN 2026) - Modul Pengolahan Terpadu
     */
    public function dataTable(Request $request)
    {
        if ($request->input('export') === 'search_csv') {
            return $this->exportSearch($request);
        }

        $viewData = $this->getSharedAnalyticsData($request);
        if ($request->ajax() || $request->wantsJson() || $request->header('X-Requested-With') === 'XMLHttpRequest') {
            return response()->json([
                'success' => true,
                'html' => view('dtsen.data', $viewData)->render()
            ]);
        }
        return view('dtsen.data', $viewData);
    }

    /** Summary-only workspace for survey datasets that do not use DTSEN's row table UI. */
    public function aggregateVariableOptions(Request $request, string $module)
    {
        $request->validate([
            'dataset_ids' => ['required', 'array', 'min:1', 'max:' . self::MAX_AGGREGATE_DATASETS],
            'dataset_ids.*' => ['required', 'string'],
            'variables' => ['nullable', 'array', 'max:12'],
            'variables.*' => ['required', 'string', 'max:160'],
        ]);
        $registry = self::aggregateDatasetRegistry($module);
        $datasets = $registry['datasets'];
        $ids = array_values(array_unique(array_filter($request->input('dataset_ids', []), fn ($id) => isset($datasets[$id]))));
        $specs = [];
        foreach ($ids as $id) {
            $dataset = $datasets[$id];
            if (!empty($dataset['database']) && is_file($dataset['database'])) {
                $specs[] = ['id' => $id, 'path' => $dataset['database'], 'title' => $dataset['name'], 'year' => $dataset['year'] ?? null];
            }
        }
        if (!$specs) return response()->json(['message' => 'Pilih setidaknya satu dataset yang siap dibaca.'], 422);
        $result = $this->runDuckDbQuery('aggregate_options', [
            'dataset_specs' => $specs,
            'variables' => array_values(array_unique($request->input('variables', []))),
        ]);
        if (!$result || !empty($result['error'])) {
            return response()->json(['message' => $result['error'] ?? 'Nilai variabel gagal dibaca dari dataset.'], 422);
        }
        $labels = array_change_key_case(self::getAllOfficialVariables(), CASE_LOWER);
        $metadataPath = self::aggregateModuleDirectory($module) . DIRECTORY_SEPARATOR . 'metadata_catalog.json';
        $catalog = is_file($metadataPath) ? json_decode(file_get_contents($metadataPath), true) : null;
        $versions = is_array($catalog['versions'] ?? null) ? $catalog['versions'] : [];
        if (!$versions) {
            $legacyPath = self::aggregateModuleDirectory($module) . DIRECTORY_SEPARATOR . 'metadata.json';
            $legacy = is_file($legacyPath) ? json_decode(file_get_contents($legacyPath), true) : null;
            if (is_array($legacy)) $versions[] = $legacy;
        }
        $valueLabels = [];
        foreach ($versions as $version) {
            foreach (($version['rules']['datasets'] ?? []) as $datasetRules) {
                foreach (($datasetRules['variables'] ?? []) as $variable) {
                    $key = strtolower((string) ($variable['key'] ?? ''));
                    if ($key && !empty($variable['label'])) $labels[$key] = $variable['label'] . ' (' . strtoupper($key) . ')';
                    foreach (($variable['rules']['allowed_codes'] ?? []) as $code) {
                        if (is_array($code) && array_key_exists('code', $code) && isset($code['label'])) $valueLabels[$key][(string) $code['code']] = (string) $code['label'];
                    }
                    foreach ($variable['raw_aliases'] ?? [] as $alias) {
                        $alias = strtolower((string) $alias);
                        if ($alias && !empty($variable['label'])) $labels[$alias] = $variable['label'] . ' (' . strtoupper($alias) . ')';
                        if ($alias && isset($valueLabels[$key])) $valueLabels[$alias] = $valueLabels[$key];
                    }
                }
            }
        }
        foreach ($result['variable_values'] ?? [] as $variable => &$values) {
            foreach ($values as &$item) {
                $code = (string) ($item['value'] ?? '');
                $name = (string) ($valueLabels[strtolower($variable)][$code] ?? '');
                $item['label'] = $name !== '' && $name !== $code ? $name . ' (' . $code . ')' : $code;
            }
            unset($item);
        }
        unset($values);
        return response()->json(['columns' => $result['columns'] ?? [], 'labels' => $labels, 'variable_values' => $result['variable_values'] ?? []]);
    }

    public function aggregateModule(Request $request, string $module)
    {
        $modules = [
            'podes' => ['name' => 'PODES', 'subtitle' => 'Potensi Desa'],
            'sakernas' => ['name' => 'SAKERNAS', 'subtitle' => 'Angkatan Kerja Nasional'],
            'susenas' => ['name' => 'SUSENAS', 'subtitle' => 'Sosial Ekonomi Nasional'],
        ];
        abort_unless(isset($modules[$module]), 404);
        $requestedGroups = array_values(array_unique(array_filter((array) $request->input('group_by', []), 'is_string')));
        $requestedGroups = array_slice($requestedGroups, 0, 3);
        $dimensionColumns = array_slice(array_values((array) $request->input('dimension_columns', [])), 0, 3);
        $dimensionValues = array_slice(array_values((array) $request->input('dimension_values', [])), 0, 3);
        $dimensionFilters = [];
        foreach ($dimensionColumns as $index => $column) {
            $rawValue = $dimensionValues[$index] ?? '';
            $value = is_scalar($rawValue) ? trim((string) $rawValue) : '';
            if (is_string($column) && $column !== '' && $value !== '') $dimensionFilters[$column] = $value;
        }
        $aggregateMethod = in_array($request->input('aggregate_method'), ['count', 'sum'], true)
            ? $request->input('aggregate_method') : 'count';
        $includeGeography = $request->boolean('include_geography');
        $targetVariable = trim((string) $request->input('target_variable', ''));
        $selectedVariables = $targetVariable !== ''
            ? [$targetVariable]
            : array_slice(array_values(array_unique(array_filter((array) $request->input('variables', []), 'is_string'))), 0, 1);
        $targetVariable = $selectedVariables[0] ?? '';
        $valueFilters = $request->input('value_filters', []);
        if (!is_array($valueFilters)) $valueFilters = [];
        $filtersActive = $request->boolean('value_filters_active');
        $registry = self::aggregateDatasetRegistry($module);
        $datasets = $registry['datasets'];
        foreach ($datasets as &$datasetEntry) {
            if (empty($datasetEntry['year']) && !empty($datasetEntry['name']) && preg_match('/(?:19|20)\d{2}/', (string) $datasetEntry['name'], $yearMatch)) {
                $datasetEntry['year'] = $yearMatch[0];
            }
        }
        unset($datasetEntry);
        $requestedIds = $request->input('dataset_ids', null);
        if (!is_array($requestedIds)) {
            $legacyId = (string) $request->input('dataset_id', $registry['active_id'] ?? '');
            $requestedIds = $legacyId !== '' ? [$legacyId] : [];
        }
        $selectedDatasetIds = array_values(array_unique(array_filter($requestedIds, fn ($id) => is_string($id) && isset($datasets[$id]))));
        if (!$selectedDatasetIds && isset($datasets[$registry['active_id'] ?? ''])) $selectedDatasetIds = [$registry['active_id']];
        $selectedDatasets = array_intersect_key($datasets, array_flip($selectedDatasetIds));
        $datasetSpecs = [];
        foreach ($selectedDatasets as $dataset) {
            if (!empty($dataset['database']) && is_file($dataset['database'])) {
                $datasetSpecs[] = ['id' => $dataset['id'], 'path' => $dataset['database'], 'title' => $dataset['name'], 'year' => $dataset['year'] ?? null];
            }
        }
        if (!$selectedDatasets) {
            $result = ['columns' => [], 'rows' => [], 'variable_values' => [], 'total_rows' => 0, 'error' => null];
        } elseif (!$datasetSpecs) {
            $result = ['columns' => [], 'rows' => [], 'variable_values' => [], 'total_rows' => 0,
                'error' => 'Berkas database dataset modul tidak ditemukan. Unggah dataset kembali.'];
        } else {
            $result = $this->runDuckDbQuery('aggregate_summary', [
                'group_by' => $requestedGroups,
                'variables' => $selectedVariables,
                'value_filters' => $valueFilters,
                'filters_active' => $filtersActive,
                'dimension_filters' => $dimensionFilters,
                'aggregate_method' => $aggregateMethod,
                'include_geography' => $includeGeography,
                'column_labels' => self::aggregateRegionLabelHints($module),
                'dataset_specs' => $datasetSpecs,
            ]) ?? ['columns' => [], 'rows' => [], 'variable_values' => [], 'total_rows' => 0,
                'error' => 'DuckDB gagal membaca dataset modul ini. Periksa log aplikasi.'];
        }
        $groupBy = isset($result['group_by']) && is_array($result['group_by']) ? $result['group_by'] : $requestedGroups;
        $regionColumns = $result['region_columns'] ?? [];
        $labels = array_change_key_case(self::getAllOfficialVariables(), CASE_LOWER);
        foreach ($result['columns'] ?? [] as $column) {
            if (!isset($labels[strtolower($column)])) $labels[strtolower($column)] = ucwords(str_replace('_', ' ', $column)) . ' (' . strtoupper($column) . ')';
        }
        $metadataVersions = self::aggregateMetadataVersions($module);
        $trainedMetadata = $metadataVersions;
        $trainedMetadataCount = 0;
        $metadataValueLabels = [];
        foreach ($metadataVersions as $version) {
          foreach (($version['rules']['datasets'] ?? []) as $datasetRules) {
            foreach ($datasetRules['variables'] ?? [] as $variable) {
                $key = strtolower((string) ($variable['key'] ?? ''));
                if ($key !== '' && !empty($variable['label'])) $labels[$key] = $variable['label'] . ' (' . strtoupper($key) . ')';
                if ($key !== '') $trainedMetadataCount++;
                foreach (($variable['rules']['allowed_codes'] ?? []) as $code) {
                    if (!is_array($code) || !array_key_exists('code', $code) || !isset($code['label'])) continue;
                    $metadataValueLabels[$key][(string) $code['code']] = (string) $code['label'];
                }
                foreach ($variable['raw_aliases'] ?? [] as $alias) {
                    $alias = strtolower((string) $alias);
                    if ($alias !== '' && !empty($variable['label'])) $labels[$alias] = $variable['label'] . ' (' . strtoupper($alias) . ')';
                    if ($alias !== '' && isset($metadataValueLabels[$key])) $metadataValueLabels[$alias] = $metadataValueLabels[$key];
                }
            }
          }
        }
        foreach ($result['variable_values'] ?? [] as $variable => &$values) {
            foreach ($values as &$item) {
                $code = (string) ($item['value'] ?? '');
                $name = (string) ($metadataValueLabels[strtolower($variable)][$code] ?? '');
                $item['label'] = $name !== '' && $name !== $code ? $name . ' (' . $code . ')' : $code;
            }
            unset($item);
        }
        unset($values);
        $comparisonColumns = [];
        $targetLabel = $targetVariable !== ''
            ? ($labels[strtolower($targetVariable)] ?? ucwords(str_replace('_', ' ', $targetVariable)))
            : 'Baris desa';
        foreach ($selectedDatasets as $dataset) {
            $year = trim((string) ($dataset['year'] ?? ''));
            $measureLabel = $aggregateMethod === 'sum' ? 'Total ' . $targetLabel : 'Jumlah desa · ' . $targetLabel;
            $header = $year !== '' ? $measureLabel . ' · ' . $year : $measureLabel . ' · ' . $dataset['name'];
            if (in_array($header, array_column($comparisonColumns, 'label'), true)) $header .= ' · ' . mb_substr($dataset['name'], 0, 36);
            $comparisonColumns[] = [
                'key' => 'jumlah_' . substr(sha1($dataset['id'] . '|count'), 0, 12),
                'label' => $header, 'id' => $dataset['id'], 'metric' => 'count',
            ];
        }
        $pivotRows = [];
        foreach ($result['rows'] ?? [] as $row) {
            $key = strtolower((string) ($row['variable'] ?? ''));
            $rawValue = (string) ($row['value'] ?? '—');
            $mappedValue = (string) ($metadataValueLabels[$key][$rawValue] ?? '');
            $row['value_label'] = $mappedValue !== '' && $mappedValue !== $rawValue
                ? $mappedValue . ' (' . $rawValue . ')'
                : $rawValue;
            $identityParts = [$key, (string) ($row['value'] ?? '')];
            foreach ($groupBy as $group) $identityParts[] = (string) ($row[$group] ?? '');
            $identity = hash('sha256', json_encode($identityParts));
            if (!isset($pivotRows[$identity])) {
                $pivotRows[$identity] = $row;
                foreach ($comparisonColumns as $column) $pivotRows[$identity][$column['key']] = 0;
            }
            foreach ($comparisonColumns as $comparisonColumn) {
                if ($comparisonColumn['id'] !== ($row['dataset_id'] ?? '')) continue;
                if ($comparisonColumn['metric'] === 'count') {
                    $amount = $aggregateMethod === 'sum'
                        ? (float) ($row['count'] ?? 0)
                        : (int) ($row['count'] ?? 0);
                    $pivotRows[$identity][$comparisonColumn['key']] = $amount;
                }
            }
        }
        $aggregateRows = array_values($pivotRows);
        if ($request->input('export_aggregate') === 'csv') {
            $exportHeaders = [$targetLabel];
            foreach ($groupBy as $group) $exportHeaders[] = $labels[strtolower($group)] ?? $group;
            foreach ($comparisonColumns as $comparisonColumn) $exportHeaders[] = $comparisonColumn['label'];
            $exportName = \Illuminate\Support\Str::slug($module . '-agregat-' . ($targetVariable ?: 'hasil')) . '.csv';
            return response()->streamDownload(function () use ($aggregateRows, $groupBy, $comparisonColumns, $exportHeaders) {
                $stream = fopen('php://output', 'w');
                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, $exportHeaders);
                foreach ($aggregateRows as $row) {
                    $record = [$row['value_label'] ?? ($row['value'] ?? '')];
                    foreach ($groupBy as $group) $record[] = $row[$group] ?? '';
                    foreach ($comparisonColumns as $comparisonColumn) $record[] = $row[$comparisonColumn['key']] ?? 0;
                    fputcsv($stream, $record);
                }
                fclose($stream);
            }, $exportName, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        $totalRows = count($aggregateRows);
        $allowedRowsPerPage = [15, 25, 50, 100];
        $rowsPerPage = (int) $request->input('rows_per_page', 15);
        if (!in_array($rowsPerPage, $allowedRowsPerPage, true)) $rowsPerPage = 15;
        $totalPages = max(1, (int) ceil($totalRows / $rowsPerPage));
        $currentPage = min(max(1, (int) $request->input('page', 1)), $totalPages);
        $aggregateRows = array_slice($aggregateRows, ($currentPage - 1) * $rowsPerPage, $rowsPerPage);
        $selectedDatasetId = count($selectedDatasetIds) === 1 ? $selectedDatasetIds[0] : '';
        $selectedDataset = count($selectedDatasets) === 1 ? reset($selectedDatasets) : null;
        return view('processing.aggregate', [
            'module' => $module,
            'moduleInfo' => $modules[$module],
            'columns' => $result['columns'] ?? [],
            'labels' => $labels,
            'datasets' => $datasets,
            'selectedDatasetId' => $selectedDatasetId,
            'selectedDatasetIds' => $selectedDatasetIds,
            'selectedDataset' => $selectedDataset,
            'trainedMetadata' => $trainedMetadata,
            'trainedMetadataCount' => $trainedMetadataCount,
            'metadataVersions' => $metadataVersions,
            'metadataLimit' => self::MAX_AGGREGATE_METADATA,
            'datasetLimit' => self::MAX_AGGREGATE_DATASETS,
            'groups' => $groupBy,
            'requestedGroups' => $requestedGroups,
            'regionColumns' => $regionColumns,
            'dimensionFilters' => $dimensionFilters,
            'aggregateMethod' => $aggregateMethod,
            'includeGeography' => $includeGeography,
            'selectedVariables' => $selectedVariables,
            'targetVariable' => $targetVariable,
            'targetLabel' => $targetLabel,
            'valueFilters' => $valueFilters,
            'filtersActive' => $filtersActive,
            'variableValues' => $result['variable_values'] ?? [],
            'aggregateRows' => $aggregateRows,
            'comparisonColumns' => $comparisonColumns,
            'totalRows' => $totalRows,
            'rowsPerPage' => $rowsPerPage,
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
            'truncated' => (bool) ($result['truncated'] ?? false),
            'activeFile' => $selectedDataset ? $selectedDataset['name'] : (count($selectedDatasets) . ' dataset dipilih'),
            'loadError' => $result['error'] ?? null,
        ]);
    }

    /**
     * Halaman Dedicated Pusat Ekspor & Pengunduhan Data (Paket ZIP: CSV/XLSX + Metadata)
     */
    public function exportPage(Request $request)
    {
        $search = trim($request->input('search', ''));
        $searchBy = trim($request->input('search_by', 'all'));
        $bulkSearch = trim($request->input('bulk_search', ''));
        $bulkField = trim($request->input('bulk_field', 'nik'));
        $qualityStatus = $request->input('quality_status', 'semua');
        $desil = $request->input('desil', 'semua');
        $orderBy = $request->input('order_by', 'id_desc');

        // Total baris yang terfilter dengan parameter pencarian saat ini
        $filteredData = $this->runDuckDbQuery('page_data', [
            'search' => $search,
            'search_by' => $searchBy,
            'bulk_search' => $bulkSearch,
            'bulk_field' => $bulkField,
            'quality_status' => $qualityStatus,
            'desil' => $desil,
            'order_by' => $orderBy,
            'page' => 1,
            'per_page' => 5,
            'filters' => $request->all(),
        ]);
        // page_data already returns both totals, so avoid starting Python twice.
        $totalRows = (int) ($filteredData['total_system_rows'] ?? 0);
        $filteredRows = (int) ($filteredData['filtered_total'] ?? $totalRows);

        $exportColumns = $search !== ''
            ? ($filteredData['matched_columns'] ?? [])
            : (($filteredData['filter_columns'] ?? []) ?: ($filteredData['db_columns'] ?? []));
        foreach (['quality_status', 'quality_issues'] as $qcColumn) {
            if (in_array($qcColumn, $filteredData['db_columns'] ?? [], true) && !in_array($qcColumn, $exportColumns, true)) {
                $exportColumns[] = $qcColumn;
            }
        }
        $officialLabels = self::getAllOfficialVariables();
        $officialLabels['quality_status'] = 'Status Pemeriksaan Kualitas';
        $officialLabels['quality_issues'] = 'Rincian Temuan Pemeriksaan Kualitas';
        $exportVariableLabels = [];
        foreach ($exportColumns as $column) {
            $columnKey = strtolower((string) $column);
            $label = $officialLabels[$columnKey] ?? \App\Services\MetadataTranslatorService::getVariableLabel($columnKey);
            if (!$label) {
                $label = preg_match('/^(?:c|col_\d+|column_\d+|unnamed(?:_\d+)?|field_\d+)$/i', $columnKey)
                    ? 'Kolom belum dipetakan'
                    : (preg_match('/^[a-z]{1,6}[0-9]{2,}[a-z0-9_]*$/i', $columnKey)
                        ? 'Variabel belum dipetakan'
                        : ucwords(str_replace(['_', '-'], ' ', $columnKey)));
            }
            $codeSuffix = '(' . strtoupper($columnKey) . ')';
            if (!str_ends_with(strtoupper(trim($label)), $codeSuffix)) {
                $label .= ' ' . $codeSuffix;
            }
            $exportVariableLabels[$column] = $label;
        }

        $exportPreviewRows = $filteredData['items'] ?? [];
        $exportPreviewColumns = array_slice($exportColumns, 0, 8);
        $exportPreviewRows = array_map(function ($row) use ($exportPreviewColumns) {
            $preview = [];
            foreach ($exportPreviewColumns as $column) {
                $value = $row[$column] ?? null;
                $normalizedColumn = strtolower((string) $column);
                if ($normalizedColumn === 'quality_issues') {
                    if (is_string($value)) {
                        $decoded = json_decode($value, true);
                        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) $value = $decoded;
                    }
                    if (is_array($value)) {
                        $issues = self::formatMissingIssues(array_values(array_filter(array_map(static fn ($issue) => trim((string) $issue), $value))));
                    } elseif (is_scalar($value)) {
                        $issues = self::formatMissingIssues(array_values(array_filter(array_map('trim', preg_split('/[,;\\n]+/', (string) $value) ?: []))));
                    } else {
                        $issues = [];
                    }
                    $shownIssues = array_slice($issues, 0, 3);
                    $value = $shownIssues
                        ? implode('; ', $shownIssues) . (count($issues) > 3 ? ' +' . (count($issues) - 3) . ' temuan lainnya' : '')
                        : 'Tidak ada temuan';
                }
                if (is_array($value) || is_object($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE);
                $value = $value === null || $value === '' ? '—' : (string) $value;
                if (preg_match('/(^|_)(nik|no_kk|kk|nomor_induk_kependudukan|nomor_kartu_keluarga)(_|$)/', $normalizedColumn)) {
                    $value = strlen($value) >= 8 ? substr($value, 0, 4) . '********' . substr($value, -4) : '****************';
                }
                $preview[$column] = $value;
            }
            return $preview;
        }, $filteredData['items'] ?? []);

        // Membaca daftar berkas ekspor yang sudah dibuat di folder src-export/
        $srcExportDir = base_path('src-export');
        $exportFiles = [];
        if (file_exists($srcExportDir)) {
            $files = scandir($srcExportDir);
            foreach ($files as $f) {
                if ($f === '.' || $f === '..' || str_starts_with($f, '.')) continue;
                $fPath = $srcExportDir . DIRECTORY_SEPARATOR . $f;
                if (is_file($fPath)) {
                    $bytes = filesize($fPath);
                    $formattedSize = $bytes >= 1048576 
                        ? round($bytes / 1048576, 2) . ' MB' 
                        : round($bytes / 1024, 1) . ' KB';

                    $exportFiles[] = [
                        'name' => $f,
                        'size' => $bytes,
                        'size_formatted' => $formattedSize,
                        'modified_at' => date('Y-m-d H:i:s', filemtime($fPath)),
                        'ext' => strtolower(pathinfo($f, PATHINFO_EXTENSION)),
                    ];
                }
            }
            usort($exportFiles, fn($a, $b) => strcmp($b['modified_at'], $a['modified_at']));
        }

        $activeFilters = array_filter([
            'search' => $search,
            'search_by' => ($searchBy !== 'all' && $search) ? $searchBy : null,
            'bulk_search' => $bulkSearch ? 'Pencarian Massal Aktif' : null,
            'quality_status' => $qualityStatus !== 'semua' ? $qualityStatus : null,
            'desil' => $desil !== 'semua' ? "Desil {$desil}" : null,
        ]);
        $extraActiveFilters = [];
        $reservedFilterKeys = ['page', 'search', 'search_by', 'bulk_search', 'bulk_field', 'quality_status', 'desil', 'order_by', 'format', 'mode', 'per_page', 'export', '_token'];
        foreach ($request->query() as $filterKey => $filterValue) {
            $normalizedKey = strtolower((string) $filterKey);
            if (in_array($normalizedKey, $reservedFilterKeys, true) || $filterValue === null || $filterValue === '') continue;
            $values = is_array($filterValue) ? $filterValue : explode(',', (string) $filterValue);
            $values = array_values(array_filter(array_map('trim', $values), fn($value) => $value !== '' && strtolower($value) !== 'semua'));
            if (empty($values)) continue;
            $label = $officialLabels[$normalizedKey] ?? \App\Services\MetadataTranslatorService::getVariableLabel($normalizedKey) ?? ucwords(str_replace(['_', '-'], ' ', $normalizedKey));
            $extraActiveFilters[] = ['label' => $label, 'value' => implode(', ', $values)];
            $activeFilters[$normalizedKey] = true;
        }

        return view('dtsen.export', compact(
            'totalRows',
            'filteredRows',
            'search',
            'searchBy',
            'bulkSearch',
            'bulkField',
            'qualityStatus',
            'desil',
            'orderBy',
            'exportFiles',
            'activeFilters',
            'extraActiveFilters',
            'exportVariableLabels',
            'exportPreviewColumns',
            'exportPreviewRows'
        ));
    }

    /**
     * Unduh berkas hasil ekspor yang tersimpan di src-export/
     */
    public function downloadExportFile(string $filename)
    {
        // Sanitasi nama berkas untuk mencegah directory traversal
        $safeName = basename($filename);
        $filePath = base_path('src-export' . DIRECTORY_SEPARATOR . $safeName);

        if (!file_exists($filePath) || !is_file($filePath)) {
            return back()->with('error', "Berkas '{$safeName}' tidak ditemukan di folder src-export/.");
        }

        $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
        $contentType = $ext === 'zip' ? 'application/zip' : ($ext === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv');

        return response()->download($filePath, $safeName, [
            'Content-Type' => $contentType,
        ]);
    }

    /**
     * Unduh Hasil Pencarian & Filter Terkini Langsung ke Berkas CSV / XLSX dalam Paket ZIP
     */
    public function exportSearchStream(Request $request)
    {
        return response()->stream(function () use ($request) {
            $send = function (array $event) {
                echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
                if (ob_get_level() > 0) @ob_flush();
                flush();
            };
            try {
                $send(['type' => 'progress', 'percent' => 2, 'message' => 'Menyiapkan ekspor...']);
                $response = $this->exportSearch($request, $send);
                if ($response instanceof \Illuminate\Http\JsonResponse) {
                    $send(['type' => 'done'] + $response->getData(true));
                } else {
                    $send(['type' => 'error', 'message' => session('error') ?? 'Ekspor gagal atau data kosong.']);
                }
            } catch (\Throwable $e) {
                report($e);
                $send(['type' => 'error', 'message' => 'Ekspor gagal. Periksa log aplikasi.']);
            }
        }, 200, ['Content-Type' => 'application/x-ndjson; charset=utf-8',
            'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no']);
    }

    public function exportSearch(Request $request, ?callable $progress = null)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        $selectedColumns = $request->input('selected_columns', []);
        if ($request->has('selected_columns_json')) {
            $selectedColumns = json_decode((string) $request->input('selected_columns_json'), true);
        }
        if ($request->input('columns_mode') === 'visible' && (!is_array($selectedColumns) || count($selectedColumns) === 0)) {
            return back()->with('error', 'Pilih minimal satu kolom tabel untuk diekspor.');
        }

        $search = trim($request->input('search', ''));
        $searchBy = trim($request->input('search_by', 'all'));
        $bulkSearch = trim($request->input('bulk_search', ''));
        $bulkField = trim($request->input('bulk_field', 'nik'));
        $exportMode = $request->input('mode', 'as_is') === 'cleaned_only' ? 'cleaned_only' : 'as_is';
        $qualityStatus = $exportMode === 'cleaned_only' ? 'Valid' : $request->input('quality_status', 'semua');
        $orderBy = $request->input('order_by', 'id_desc');
        $qcOutput = $request->input('qc_output') === 'qc_txt' ? 'qc_txt' : 'data';
        $format = strtolower(trim($request->input('format', 'xlsx')));
        $isExcel = in_array($format, ['xlsx', 'xls', 'excel']);
        $fileExt = $isExcel ? 'xlsx' : 'csv';

        $srcExportDir = base_path('src-export');
        if (!file_exists($srcExportDir)) {
            @mkdir($srcExportDir, 0777, true);
        }
        if (!is_dir($srcExportDir) || !is_writable($srcExportDir)) {
            return back()->with('error', 'Folder src-export/ tidak dapat ditulis. Periksa izin folder lalu coba lagi.');
        }
        if (!class_exists(\ZipArchive::class)) {
            return back()->with('error', 'Ekstensi PHP ZipArchive belum aktif, jadi paket ZIP tidak dapat dibuat.');
        }

        $timestamp = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $dataFileName = 'Hasil_Pencarian_DTSEN_' . $timestamp . '.' . $fileExt;
        $exportPath = $srcExportDir . DIRECTORY_SEPARATOR . $dataFileName;
        $qcReportName = 'QC_' . $timestamp . '.txt';
        $qcReportPath = $srcExportDir . DIRECTORY_SEPARATOR . $qcReportName;

        $labelPath = $exportPath . '.labels.json';
        $labels = array_change_key_case(array_replace(
            self::getAllOfficialVariables(),
            \App\Services\MetadataTranslatorService::getActiveVariableLabels(),
            [
                'quality_status' => 'Status Pemeriksaan Kualitas',
                'quality_issues' => 'Rincian Temuan Pemeriksaan Kualitas',
            ]
        ), CASE_LOWER);
        if (file_put_contents($labelPath, json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false) {
            return back()->with('error', 'Daftar nama variabel ekspor gagal disiapkan.');
        }
        try {
            $progressFile = $progress ? tempnam(storage_path('app'), 'export-progress-') : null;
            if ($progress && !$progressFile) throw new \RuntimeException('Status ekspor tidak dapat dibuat.');
            $exportResult = $this->runDuckDbQuery('export_search_csv', [
                'search' => $search,
                'search_by' => $searchBy,
                'bulk_search' => $bulkSearch,
                'bulk_field' => $bulkField,
                'quality_status' => $qualityStatus,
                'mode' => $exportMode,
                'order_by' => $orderBy,
                'filters' => $request->all(),
                'selected_columns' => $selectedColumns,
                'columns_mode' => $request->input('columns_mode', $search !== '' ? 'search' : 'filters'),
                'qc_output' => $qcOutput,
                'qc_report_path' => $qcOutput === 'qc_txt' ? $qcReportPath : null,
                'label_path' => $labelPath,
                'export_path' => $exportPath,
                'limit' => 0
            ] + ($progressFile ? ['progress_path' => $progressFile] : []), $progress);
        } finally {
            @unlink($labelPath);
            if (!empty($progressFile)) @unlink($progressFile);
        }

        clearstatcache(true, $exportPath);
        if ($exportResult !== null && file_exists($exportPath) && filesize($exportPath) > 0) {
            $dataFileSize = filesize($exportPath);

            // Siapkan metadata.txt untuk disertakan ke dalam paket ZIP
            $totalExportedRows = $exportResult['rows'] ?? 0;
            $metadataContent = "================================================================================\n" .
                "           METADATA AUDIT & INFORMASI PENCARIAN DATA DTSEN 2026                 \n" .
                "================================================================================\n" .
                "Waktu Ekspor           : " . date('Y-m-d H:i:s') . "\n" .
                "Format Berkas Data     : " . strtoupper($fileExt) . " (." . $fileExt . ")\n" .
                "Nama Berkas Data       : " . $dataFileName . "\n" .
                "Total Baris Diekspor   : " . number_format($totalExportedRows) . " Baris Data\n" .
                "Kata Kunci Pencarian   : " . ($search ? "'{$search}' (Kolom: {$searchBy})" : '(Semua data terfilter)') . "\n";

            if (!empty($bulkSearch)) {
                $bulkCount = count(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $bulkSearch))));
                $metadataContent .= "Pencarian Massal (Bulk): {$bulkCount} entri ({$bulkField})\n";
            }

            $metadataContent .= "Mode Ekspor            : " . ($exportMode === 'cleaned_only' ? 'Hanya Baris Valid' : 'Semua Status QC yang Cocok Filter') . "\n" .
                "Filter Status Validasi : " . ($qualityStatus !== 'semua' ? $qualityStatus : 'Semua Status Kualitas') . "\n" .
                "Penempatan Hasil QC    : " . ($qcOutput === 'qc_txt' ? "Berkas {$qcReportName}" : "Kolom pada berkas data") . "\n" .
                "Urutan Data (Order)    : {$orderBy}\n" .
                "Paket Berkas Hasil     : ZIP Archive (.ZIP) memuat Berkas Data + Metadata.txt" .
                ($qcOutput === 'qc_txt' ? " + QC.txt\n" : "\n") .
                "--------------------------------------------------------------------------------\n" .
                "Catatan Kepatuhan: Berkas diekspor otomatis sesuai regulasi tata kelola BSSN\n" .
                "dan UU Pelindungan Data Pribadi (UU PDP No. 27/2022).\n" .
                "================================================================================\n";

            // Buat paket ZIP yang memuat file data (CSV / XLSX) + metadata.txt
            if ($progress) $progress(['type' => 'progress', 'percent' => 93, 'message' => 'Membuat paket ZIP...']);
            $zipName = 'Hasil_Pencarian_DTSEN_' . $timestamp . '.zip';
            $zipPath = $srcExportDir . DIRECTORY_SEPARATOR . $zipName;

            $zip = new \ZipArchive();
            $zipOpened = $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            if ($zipOpened !== true) {
                @unlink($exportPath);
                @unlink($qcReportPath);
                return back()->with('error', 'Paket ZIP tidak dapat dibuat. Periksa izin tulis folder src-export/.');
            }

            $zipContentsAdded = $zip->addFile($exportPath, $dataFileName)
                && $zip->addFromString('metadata.txt', $metadataContent);
            if ($zipContentsAdded && $qcOutput === 'qc_txt') {
                $zipContentsAdded = is_file($qcReportPath) && $zip->addFile($qcReportPath, 'QC.txt');
            }
            if ($zipContentsAdded && method_exists($zip, 'setCompressionName')) {
                $zip->setCompressionName(
                    $dataFileName,
                    $fileExt === 'xlsx' ? \ZipArchive::CM_STORE : \ZipArchive::CM_DEFLATE,
                    $fileExt === 'xlsx' ? 0 : 1
                );
            }
            if ($progress) $progress(['type' => 'progress', 'percent' => 97, 'message' => 'Menyelesaikan arsip ZIP...']);
            $zipClosed = $zip->close();
            clearstatcache(true, $zipPath);
            $zipSize = file_exists($zipPath) ? filesize($zipPath) : 0;
            if (!$zipContentsAdded || !$zipClosed || $zipSize <= 0) {
                @unlink($zipPath);
                @unlink($exportPath);
                @unlink($qcReportPath);
                return back()->with('error', 'Paket ZIP gagal diselesaikan. Silakan coba ekspor kembali.');
            }

            // Hapus file data sementara setelah paket ZIP berhasil diverifikasi.
            @unlink($exportPath);
            if ($qcOutput === 'qc_txt') {
                @unlink($qcReportPath);
            }

            self::logActivity('SUCCESS', "Hasil pencarian berhasil diekspor ke paket ZIP 'src-export/{$zipName}' (" . number_format($zipSize) . " bytes).");

            \App\Services\TransactionLogger::record(
                'EKSPOR_DATA_ZIP',
                "Ekspor hasil pencarian berhasil disimpan dalam paket ZIP: 'src-export/{$zipName}'",
                [
                    'paket_zip' => $zipName,
                    'format_data' => strtoupper($fileExt),
                    'total_baris' => $totalExportedRows,
                    'ukuran' => number_format($zipSize) . ' bytes',
                    'kata_kunci' => $search ?: '(Semua data terfilter)',
                    'urutan' => $orderBy,
                ]
            );

            if (function_exists('gc_collect_cycles')) {
                gc_collect_cycles();
            }

            if ($progress) {
                return response()->json(['download_url' => route('dtsen.export.download', ['filename' => $zipName]),
                    'filename' => $zipName, 'rows' => $totalExportedRows]);
            }
            return response()->streamDownload(function () use ($zipPath) {
                $stream = fopen($zipPath, 'rb');
                if ($stream) {
                    fpassthru($stream);
                    fclose($stream);
                }
            }, $zipName, [
                'Content-Type' => 'application/zip',
                'Content-Length' => $zipSize,
            ]);
        }

        @unlink($exportPath);
        @unlink($qcReportPath);
        return back()->with('error', 'Gagal membuat berkas ekspor hasil pencarian atau data kosong.');
    }

    /**
     * Halaman 2: Metrik Kualitas & Ringkasan Data (QC)
     */
    public function qualityCheck(Request $request)
    {
        $viewData = $this->getSharedAnalyticsData($request);
        return view('dtsen.quality', $viewData);
    }

    /**
     * Halaman 3: Diagram KPI & Peringkat Variabel
     */
    public function kpiAnalytics(Request $request)
    {
        $viewData = $this->getSharedAnalyticsData($request);
        return view('dtsen.kpi', $viewData);
    }

    /**
     * Halaman 4: Analisis Finansial & Gaji Subjek
     */
    public function salaryAnalytics(Request $request)
    {
        $viewData = $this->getSharedAnalyticsData($request);

        // Filter daftar kolom/header yang valid untuk pengelompokan analisis gaji (exclude identifier unik & nominal gaji)
        $excludedKeys = [
            'id', 'nik', 'nomor_induk_kependudukan', 'no_kk', 'kk', 'nomor_kartu_keluarga',
            'created_at', 'updated_at', 'extra_attributes', 'quality_issues', 'nama', 'nama_lengkap',
            'gaji_bulanan', 'gaji', 'val'
        ];

        $activeColumnsMap = $viewData['activeColumnsMap'] ?? [];
        $salaryAvailableDimensions = [];
        foreach ($activeColumnsMap as $colKey => $colLabel) {
            if (!in_array(strtolower($colKey), $excludedKeys)) {
                $salaryAvailableDimensions[$colKey] = $colLabel;
            }
        }

        // Tentukan header/dimensi pengelompokan aktif yang dipilih pengguna
        $defaultGroupCol = 'jenis_kelamin';
        if (!isset($salaryAvailableDimensions[$defaultGroupCol])) {
            foreach (['status_bekerja', 'desil_nasional', 'status_kawin', 'pendidikan', 'kecamatan'] as $prefKey) {
                if (isset($salaryAvailableDimensions[$prefKey])) {
                    $defaultGroupCol = $prefKey;
                    break;
                }
            }
            if (!isset($salaryAvailableDimensions[$defaultGroupCol]) && !empty($salaryAvailableDimensions)) {
                $defaultGroupCol = array_key_first($salaryAvailableDimensions);
            }
        }

        $salaryGroupCol = $request->input('salary_group_col', $defaultGroupCol);
        if (!isset($salaryAvailableDimensions[$salaryGroupCol]) && !empty($salaryAvailableDimensions)) {
            $salaryGroupCol = array_key_first($salaryAvailableDimensions);
        }

        $salaryMetricVar = $request->input('salary_metric_var', ($viewData['hasSalaryColumn'] ? 'gaji_bulanan' : 'gaji'));
        $salarySort = $request->input('salary_sort', 'avg_desc');
        $salaryLimit = (int)$request->input('salary_limit', 50);

        // Eksekusi DuckDB Salary Breakdown Query
        $breakdownParams = [
            'group_col' => $salaryGroupCol,
            'salary_var' => $salaryMetricVar,
            'sort_by' => $salarySort,
            'limit' => $salaryLimit,
            'search' => $request->input('salary_search', ''),
            'quality_status' => $request->input('quality_status', 'semua'),
            'filters' => $request->all()
        ];

        $salaryBreakdownData = $this->runDuckDbQuery('salary_breakdown', $breakdownParams) ?? [
            'group_col' => $salaryGroupCol,
            'group_label' => $salaryAvailableDimensions[$salaryGroupCol] ?? $salaryGroupCol,
            'salary_col' => $salaryMetricVar,
            'items' => [],
            'summary' => ['total_count' => 0, 'total_avg' => 0, 'total_min' => 0, 'total_max' => 0, 'grand_sum' => 0, 'category_count' => 0]
        ];

        // Ekspor CSV jika diminta pengguna
        if ($request->input('export') === 'salary_breakdown_csv') {
            $groupName = $salaryAvailableDimensions[$salaryGroupCol] ?? $salaryGroupCol;
            $fileName = 'Analisis_Gaji_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $salaryGroupCol) . '_' . date('Ymd_His') . '.csv';
            
            $headers = [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
                'Pragma' => 'no-cache',
                'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
                'Expires' => '0',
            ];

            return response()->stream(function() use ($salaryBreakdownData, $groupName) {
                $handle = fopen('php://output', 'w');
                // UTF-8 BOM untuk Microsoft Excel
                fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));
                fputcsv($handle, [
                    'Peringkat',
                    "Kategori ({$groupName})",
                    'Jumlah Subjek (N)',
                    'Proporsi Populasi (%)',
                    'Gaji Rata-Rata (AVG Rp)',
                    'Gaji Median (Rp)',
                    'Gaji Minimum (MIN Rp)',
                    'Gaji Maksimum (MAX Rp)',
                    'Total Agregat Gaji (SUM Rp)',
                    'Pangsa Anggaran Gaji (%)'
                ]);

                foreach ($salaryBreakdownData['items'] as $idx => $it) {
                    fputcsv($handle, [
                        $idx + 1,
                        $it['category'],
                        $it['count'],
                        $it['pct_count'] . '%',
                        $it['avg'],
                        $it['median'],
                        $it['min'],
                        $it['max'],
                        $it['sum'],
                        $it['pct_sum'] . '%'
                    ]);
                }

                // Baris Ringkasan Grand Total
                $sum = $salaryBreakdownData['summary'] ?? [];
                fputcsv($handle, [
                    'TOTAL',
                    'Semua Kategori (' . ($sum['category_count'] ?? 0) . ' Kategori)',
                    $sum['total_count'] ?? 0,
                    '100%',
                    $sum['total_avg'] ?? 0,
                    '-',
                    $sum['total_min'] ?? 0,
                    $sum['total_max'] ?? 0,
                    $sum['grand_sum'] ?? 0,
                    '100%'
                ]);

                fclose($handle);
            }, 200, $headers);
        }

        $salaryBreakdownItems = $salaryBreakdownData['items'] ?? [];
        $salaryBreakdownSummary = $salaryBreakdownData['summary'] ?? [];

        // Hitung Kategori Tertinggi & Terendah untuk insight cards
        $sortedByAvg = collect($salaryBreakdownItems)->sortByDesc('avg')->values();
        $salaryTopCategory = $sortedByAvg->first() ?: null;
        $salaryBottomCategory = $sortedByAvg->last() ?: null;
        $salaryDisparityRatio = ($salaryBottomCategory && ($salaryBottomCategory['avg'] ?? 0) > 0 && $salaryTopCategory) 
            ? round(($salaryTopCategory['avg'] ?? 0) / $salaryBottomCategory['avg'], 2) 
            : 1.0;

        $importFilterableColumns = $viewData['importFilterableColumns'] ?? [];

        // Pemilahan dinamis kolom filter primer (5 kolom teratas) & ekstra (kolom sisanya dari dataset)
        $primaryFilterColumns = [];
        $extraFilterColumns = [];
        $preferredPrimaryKeys = ['jenis_kelamin', 'provinsi', 'desil_nasional', 'usia', 'status_bekerja', 'pendidikan'];
        foreach ($preferredPrimaryKeys as $ppk) {
            if (isset($importFilterableColumns[$ppk])) {
                $primaryFilterColumns[$ppk] = $importFilterableColumns[$ppk];
            }
        }
        foreach ($importFilterableColumns as $ifKey => $ifLabel) {
            if (!isset($primaryFilterColumns[$ifKey])) {
                if (count($primaryFilterColumns) < 5) {
                    $primaryFilterColumns[$ifKey] = $ifLabel;
                } else {
                    $extraFilterColumns[$ifKey] = $ifLabel;
                }
            }
        }

        // Kolom metadata yang ditampilkan di tabel data (dinamis sesuai yang ada di dataset)
        $displayMetadataCols = [];
        $preferredTableCols = ['jenis_kelamin', 'usia', 'desil_nasional', 'provinsi', 'status_bekerja', 'status_kawin'];
        foreach ($preferredTableCols as $ptk) {
            if (isset($activeColumnsMap[$ptk])) {
                $displayMetadataCols[$ptk] = $activeColumnsMap[$ptk];
            }
        }
        foreach ($activeColumnsMap as $acKey => $acLabel) {
            if (count($displayMetadataCols) >= 6) break;
            if (!in_array($acKey, $excludedKeys) && !isset($displayMetadataCols[$acKey])) {
                $displayMetadataCols[$acKey] = $acLabel;
            }
        }

        $viewData = array_merge($viewData, compact(
            'salaryAvailableDimensions',
            'salaryGroupCol',
            'salaryMetricVar',
            'salarySort',
            'salaryLimit',
            'salaryBreakdownData',
            'salaryBreakdownItems',
            'salaryBreakdownSummary',
            'salaryTopCategory',
            'salaryBottomCategory',
            'salaryDisparityRatio',
            'primaryFilterColumns',
            'extraFilterColumns',
            'displayMetadataCols'
        ));

        return view('dtsen.salary', $viewData);
    }

    /**
     * Halaman 5: Audit Temuan Error & Anomali Data
     */
    public function issueAudit(Request $request)
    {
        // Default hanya muat baris data yang bermasalah / anomali
        if (!$request->filled('quality_status') || $request->input('quality_status') === 'semua') {
            $request->merge(['quality_status' => 'error']);
        }
        $viewData = $this->getSharedAnalyticsData($request);
        $viewData['currentQualityStatus'] = $request->input('quality_status', 'error');
        return view('dtsen.audit', $viewData);
    }

    /**
     * Halaman 6: Manajemen Berkas & Ingesti / Ekspor
     */
    public function filesManagement(Request $request)
    {
        $viewData = $this->getSharedAnalyticsData($request);
        return view('dtsen.files', $viewData);
    }

    /**
     * Unggah berkas dataset baru langsung ke folder src-dtsen/
     */
    public function uploadDatasetFile(Request $request)
    {
        $request->validate([
            'dataset_file' => 'required|file',
        ]);

        try {
            $file = $request->file('dataset_file');
            $originalName = $file->getClientOriginalName();
            $ext = strtolower($file->getClientOriginalExtension());
            $allowedExtensions = ['csv', 'xlsx', 'xls', 'dbf', 'zip', 'parquet', 'pq', 'json', 'jsonl', 'ndjson', 'tsv', 'txt', 'dat', 'ods'];

            if (!in_array($ext, $allowedExtensions)) {
                return back()->with('error', 'Format berkas tidak didukung. Harap unggah berkas CSV, Excel (XLSX/XLS), Parquet, JSON, TSV, DBF, ODS, atau ZIP.');
            }

            $srcDtsenDir = base_path('src-dtsen');
            if (!is_dir($srcDtsenDir)) {
                mkdir($srcDtsenDir, 0755, true);
            }

            // Bersihkan nama berkas agar aman dari directory traversal
            $safeName = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $originalName);
            $targetPath = $srcDtsenDir . DIRECTORY_SEPARATOR . $safeName;

            // Jika berkas sudah ada, beri timestamp agar tidak menimpa tanpa sengaja
            if (file_exists($targetPath)) {
                $baseName = pathinfo($safeName, PATHINFO_FILENAME);
                do {
                    $safeName = $baseName . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                } while (file_exists($srcDtsenDir . DIRECTORY_SEPARATOR . $safeName));
            }

            // Validasi integritas & duplikasi via cryptographic SHA-256 hash
            $tempPath = $file->getRealPath();
            $dupCheck = \App\Services\DatasetIntegrityService::checkDuplicateUpload($tempPath, $originalName, $srcDtsenDir);
            $shaShort = !empty($dupCheck['sha256']) ? substr($dupCheck['sha256'], 0, 12) : '';

            $file->move($srcDtsenDir, $safeName);
            $savedFullPath = $srcDtsenDir . DIRECTORY_SEPARATOR . $safeName;
            if (!empty($dupCheck['sha256'])) {
                \App\Services\DatasetIntegrityService::rememberHash($savedFullPath, $dupCheck['sha256']);
            }

            $userName = \Illuminate\Support\Facades\Auth::check() ? \Illuminate\Support\Facades\Auth::user()->name : 'Pengguna';

            // Jika berkas yang diunggah berformat ZIP, ekstrak langsung ke src-dtsen, latih codebook, dan muat dataset utama!
            if ($ext === 'zip') {
                $zipMsg = null;
                $zipRes = $this->processZipArchive($savedFullPath, $zipMsg);

                \App\Services\AuditLogger::log(
                    'DATASET_ZIP_UPLOADED_EXTRACTED',
                    "Pengguna '{$userName}' mengunggah & mengekstrak arsip ZIP '{$safeName}' ({$zipRes['extracted_count']} berkas) ke folder src-dtsen/.",
                    'SUCCESS'
                );

                \App\Services\TransactionLogger::record(
                    'EKSTRAK_ZIP_DATASET',
                    "Unggah & ekstraksi otomatis ZIP: '{$safeName}'",
                    ['berkas' => $safeName, 'hasil' => $zipRes]
                );

                $redirectRoute = ($request->input('source') === 'data') ? 'dtsen.data' : 'dtsen.data';
                return redirect()->route($redirectRoute)->with('success', "Arsip ZIP '{$safeName}' berhasil diunggah & langsung diekstrak ke src-dtsen/! {$zipMsg}");
            }

            if (!empty($dupCheck['is_duplicate'])) {
                \App\Services\AuditLogger::log(
                    'DATASET_DUPLICATE_UPLOADED',
                    "Pengguna '{$userName}' mengunggah berkas '{$safeName}' yang memiliki hash SHA-256 identik ({$shaShort}) dengan '{$dupCheck['matching_file']}'.",
                    'WARNING'
                );

                $redirectRoute = ($request->input('source') === 'data') ? 'dtsen.data' : 'dtsen.files';
                return redirect()->route($redirectRoute)->with('warning', "Peringatan Duplikasi: Berkas '{$safeName}' berhasil disimpan, namun terdeteksi memiliki isi identik (SHA-256: {$shaShort}...) dengan berkas '{$dupCheck['matching_file']}' yang sudah ada di folder src-dtsen/.");
            }

            \App\Services\AuditLogger::log(
                'DATASET_UPLOADED',
                "Pengguna '{$userName}' berhasil mengunggah berkas dataset '{$safeName}' (SHA-256: {$shaShort}) ke folder src-dtsen/.",
                'SUCCESS'
            );

            \App\Services\TransactionLogger::record(
                'UNGGAH_DATASET',
                "Unggah berkas dataset baru: '{$safeName}'",
                ['berkas' => $safeName, 'sha256' => $shaShort]
            );

            if (function_exists('gc_collect_cycles')) {
                gc_collect_cycles();
            }

            $redirectRoute = ($request->input('source') === 'data') ? 'dtsen.data' : 'dtsen.files';
            return redirect()->route($redirectRoute)->with('success', "Berkas '{$safeName}' (SHA-256: {$shaShort}...) berhasil disimpan ke folder src-dtsen/ dan siap untuk diproses!");
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal mengunggah berkas: ' . $e->getMessage());
        }
    }

    /**
     * Ekstraksi & Pemrosesan Otomatis Paket Arsip ZIP ke src-dtsen/
     * - Mengekstrak seluruh berkas data (CSV, XLSX, XLS, DBF)
     * - Mendeteksi & melatih metadata BAST/PODES otomatis jika ada berkas codebook
     * - Memuat dataset data utama langsung ke Data Master tanpa perlu kerja dua kali
     */
    public function processZipArchive(string $zipPath, ?string &$message = null): array
    {
        if (!class_exists('ZipArchive')) {
            $message = 'Ekstensi PHP ZipArchive tidak aktif pada server ini.';
            return ['success' => false, 'message' => $message];
        }

        $zip = new \ZipArchive();
        $res = $zip->open($zipPath);
        if ($res !== true) {
            $message = "Gagal membuka arsip ZIP (Kode status: {$res}).";
            return ['success' => false, 'message' => $message];
        }

        $srcDtsenDir = base_path('src-dtsen');
        if (!is_dir($srcDtsenDir)) {
            @mkdir($srcDtsenDir, 0777, true);
        }

        $extractedFiles = [];
        $dataFiles = [];
        $codebookFiles = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $entryName = $stat['name'] ?? '';

            // Abaikan folder, file macOS __MACOSX, dan file tersembunyi
            if (empty($entryName) || str_ends_with($entryName, '/') || str_starts_with($entryName, '__MACOSX') || str_contains($entryName, '/.') || str_starts_with($entryName, '.')) {
                continue;
            }

            // Keamanan zip-slip: buang traversal
            $cleanName = basename($entryName);
            if (empty($cleanName) || $cleanName === '.' || $cleanName === '..') {
                continue;
            }
            $cleanName = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $cleanName);

            $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));
            $targetExtractedPath = $srcDtsenDir . DIRECTORY_SEPARATOR . $cleanName;

            // Ekstrak isi file
            $stream = $zip->getStream($entryName);
            if ($stream) {
                file_put_contents($targetExtractedPath, stream_get_contents($stream));
                fclose($stream);
                $extractedFiles[] = $cleanName;

                // Deteksi file kamus/metadata
                $lowerName = strtolower($cleanName);
                if (
                    str_contains($lowerName, 'variabel') || 
                    str_contains($lowerName, 'metadata') || 
                    str_contains($lowerName, 'codebook') || 
                    str_contains($lowerName, 'kamus') ||
                    str_contains($lowerName, 'katalog')
                ) {
                    $codebookFiles[] = $targetExtractedPath;
                } elseif (in_array($ext, ['csv', 'xlsx', 'xls', 'dbf', 'txt', 'parquet', 'pq', 'json', 'jsonl', 'ndjson', 'tsv', 'dat', 'ods'])) {
                    $dataFiles[] = $targetExtractedPath;
                }
            }
        }
        $zip->close();

        if (empty($extractedFiles)) {
            $message = 'Arsip ZIP kosong atau tidak memuat berkas yang valid.';
            return ['success' => false, 'message' => $message];
        }

        // 1. Latih Metadata Otomatis jika terdapat berkas codebook/kamus
        $trainedCount = 0;
        $pyBin = $this->getPythonBinary();
        $trainingErrors = [];
        foreach ($codebookFiles as $cbPath) {
            try {
                $result = \App\Services\BastMetadataQualityService::trainFromLocalFile($cbPath);
                if (!$result['success']) {
                    $trainingErrors[] = basename($cbPath) . ' ' . $result['message'];
                    continue;
                }
                \App\Services\OfficialMetadataCatalog::archive(
                    basename($cbPath), basename($cbPath), date('Y'), basename($cbPath),
                    $result['rules'], $result['archived_file']
                );
                $trainedCount++;
            } catch (\Throwable $e) {
                $trainingErrors[] = basename($cbPath) . ' ' . $e->getMessage();
            }
        }
        \App\Services\MetadataTranslatorService::clearCache();

        // 2. Tentukan berkas data utama yang akan langsung dimuat
        $primaryDataPath = null;
        if (!empty($dataFiles)) {
            // Urutkan prioritas berkas dataset
            usort($dataFiles, function($a, $b) {
                $extA = strtolower(pathinfo($a, PATHINFO_EXTENSION));
                $extB = strtolower(pathinfo($b, PATHINFO_EXTENSION));
                $priority = ['csv' => 10, 'xlsx' => 9, 'parquet' => 8, 'pq' => 8, 'json' => 7, 'jsonl' => 7, 'tsv' => 6, 'xls' => 5, 'dbf' => 4, 'ods' => 3, 'txt' => 2, 'dat' => 1];
                $scoreA = $priority[$extA] ?? 0;
                $scoreB = $priority[$extB] ?? 0;
                return $scoreB <=> $scoreA;
            });
            $primaryDataPath = $dataFiles[0];
        }

        $primaryName = $primaryDataPath ? basename($primaryDataPath) : null;
        $loadedRows = 0;

        // 3. Muat berkas utama langsung ke DuckDB jika ada data
        if ($primaryDataPath && file_exists($primaryDataPath)) {
            $ext = strtolower(pathinfo($primaryDataPath, PATHINFO_EXTENSION));
            $fSize = filesize($primaryDataPath);
            $fastImportExts = ['csv', 'txt', 'dbf', 'parquet', 'pq', 'json', 'jsonl', 'ndjson', 'tsv', 'dat', 'ods', 'xlsx', 'xls', 'xlsm'];
            
            if (in_array($ext, $fastImportExts) && $pyBin) {
                $fastScript = base_path('scratch/fast_import.py');
                $dbPath = database_path('dataset.duckdb');
                if (file_exists($fastScript)) {
                    $cmd = "{$pyBin} " . escapeshellarg($fastScript) . " " . escapeshellarg($primaryDataPath) . " " . escapeshellarg($dbPath) . " " . escapeshellarg($primaryName) . " 2>&1";
                    $out = @shell_exec($cmd);
                    if ($out && str_contains($out, '[SUCCESS]')) {
                        $this->processImportOutput($out, $primaryName, $fSize);
                        if (preg_match('/Impor\s+([0-9.,]+)\s+baris/', $out, $matches)) {
                            $loadedRows = (int)str_replace(['.', ','], '', $matches[1]);
                        }
                    }
                }
            } else {
                try {
                    $res = \App\Services\DtsenImportService::parseAndImportFile($primaryDataPath, $ext, $primaryName, $fSize);
                    $loadedRows = $res['total_rows'] ?? 0;
                    session(['active_dataset_file' => $primaryName]);
                    \Illuminate\Support\Facades\Cache::forever('active_dataset_file', $primaryName);
                    @file_put_contents(database_path('active_dataset.json'), json_encode([
                        'active_dataset_file' => $primaryName,
                        'total_rows' => $loadedRows,
                        'imported_at' => date('Y-m-d H:i:s')
                    ]));
                } catch (\Throwable $e) {}
            }
        }

        $detailMsg = count($extractedFiles) . " berkas diekstrak ke folder src-dtsen/.";
        if ($trainedCount > 0) {
            $detailMsg .= " {$trainedCount} berkas kamus metadata otomatis dilatih.";
        }
        if ($trainingErrors) {
            $detailMsg .= ' Training gagal untuk ' . count($trainingErrors) . ' berkas. ' . implode(' ', $trainingErrors);
        }
        if ($primaryName) {
            $detailMsg .= " Dataset '{$primaryName}' langsung dimuat ke Data Master (" . number_format($loadedRows) . " baris).";
        }

        $message = $detailMsg;
        return [
            'success' => true,
            'extracted_count' => count($extractedFiles),
            'extracted_files' => $extractedFiles,
            'data_files' => array_map('basename', $dataFiles),
            'codebook_files' => array_map('basename', $codebookFiles),
            'primary_file' => $primaryName,
            'loaded_rows' => $loadedRows,
            'message' => $detailMsg,
        ];
    }

    /**
     * Pelajari dan Daftarkan Variabel Baru dari Dataset Aktif ke Kamus Metadata Resmi
     */
    public function trainActiveColumns(Request $request)
    {
        try {
            $result = \App\Services\BastMetadataQualityService::scanAndLearnFromActiveDataset();
            if (!$result['success']) return response()->json($result, 422);
            self::logActivity('SUCCESS', 'Memindai variabel dataset aktif.');
            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'stats' => ['new_variables' => $result['total_variables']],
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal memindai variabel: ' . $e->getMessage()], 500);
        }
    }

    public function mapUnknownVariable(Request $request)
    {
        $data = $request->validate([
            'column' => 'required|string|max:160',
            'label' => 'required|string|max:160',
        ]);
        $rawKey = trim($data['column']);
        $key = strtolower(trim(preg_replace('/[^a-zA-Z0-9_]/', '_', $rawKey), '_'));
        if ($key === '') return back()->with('error', 'Kode variabel tidak valid.');

        $variable = [
            'key' => $key,
            'label' => trim($data['label']),
            'definition' => 'Label ditetapkan pengguna berdasarkan pemeriksaan contoh nilai dataset.',
            'category' => 'Pemetaan Manual Pengguna',
            'source' => 'user_mapped',
            'raw_aliases' => [$rawKey, $key],
        ];
        foreach (\App\Services\BastMetadataQualityService::getActiveRules()['datasets'] as $dataset) {
            foreach ($dataset['variables'] ?? [] as $existing) {
                if (strtolower($existing['key'] ?? '') === $key) {
                    $variable = array_merge($existing, $variable);
                }
            }
        }
        $rules = [
            'metadata_info' => ['title' => 'Pemetaan Manual', 'version' => date('Y-m-d')],
            'datasets' => ['variabel_tambahan' => ['variables' => [$variable]]],
            'total_variables' => 1,
        ];
        \App\Services\OfficialMetadataCatalog::archive('Pemetaan ' . $key, 'Pemetaan Manual', date('Y'), $key, $rules);
        \App\Services\MetadataTranslatorService::clearCache();
        return back()->with('success', "Label '{$data['label']}' disimpan untuk variabel {$rawKey}.");
    }

    private function maskUnknownVariableSample($value): string
    {
        $value = trim((string)$value);
        if (preg_match('/^\d{12,}$/', $value)) return substr($value, 0, 4) . str_repeat('*', max(4, strlen($value) - 8)) . substr($value, -4);
        if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
            [$name, $domain] = explode('@', $value, 2);
            return substr($name, 0, 1) . '***@' . $domain;
        }
        return mb_strlen($value) > 64 ? mb_substr($value, 0, 61) . '...' : $value;
    }

    /**
     * Tampilan Terpadu (All-in-One Dashboard)
     */
    public function index(Request $request)
    {
        $viewData = $this->getSharedAnalyticsData($request);
        if ($request->ajax() || $request->wantsJson() || $request->header('X-Requested-With') === 'XMLHttpRequest') {
            return response()->json([
                'success' => true,
                'html' => view('dtsen.index', $viewData)->render()
            ]);
        }
        return view('dtsen.index', $viewData);
    }

    /**
     * Helper proses output dari Python Fast Import Engine
     */
    private static function formatMissingIssues(array $issues): array
    {
        return array_map(static function ($issue) {
            if (!is_string($issue) || !str_starts_with($issue, '[KOSONG] ')) return $issue;
            $key = substr($issue, strlen('[KOSONG] '));
            $label = \App\Services\MetadataTranslatorService::getVariableLabel($key)
                ?? ucwords(str_replace('_', ' ', $key));
            return '[KOSONG] ' . $label;
        }, $issues);
    }

    private function processImportOutput(string $output, string $fileName, int $fileSize): void
    {
        \App\Services\BastMetadataQualityService::finalizeImportedMetadata();
        $uploadedHeaders = self::getAllOfficialVariables();

        if (preg_match('/\[HEADERS_JSON\]\s*(\[.*\])/', $output, $matches)) {
            $parsedHeaders = json_decode($matches[1], true);
            if (is_array($parsedHeaders) && count($parsedHeaders) > 0) {
                $dynamicHeadersMap = [];
                foreach ($parsedHeaders as $h) {
                    $k = strtolower(trim(str_replace([' ', '.'], '_', $h)));
                    $dynamicHeadersMap[$k] = ucwords(str_replace('_', ' ', $k));
                }
                if (!empty($dynamicHeadersMap)) {
                    $uploadedHeaders = array_merge($uploadedHeaders, $dynamicHeadersMap);
                }
            }
        }

        $actualRows = 0;
        if (preg_match('/\[SUMMARY_STATS\]\s*(\{.*\})/', $output, $sm)) {
            $parsedStats = json_decode($sm[1], true);
            if (is_array($parsedStats)) {
                session(['dataset_summary_stats' => $parsedStats]);
                if (isset($parsedStats['total_rows'])) {
                    $actualRows = (int)$parsedStats['total_rows'];
                }
            }
        }
        if ($actualRows === 0 && preg_match('/Impor\s+([0-9.,]+)\s+baris/', $output, $rm)) {
            $actualRows = (int)str_replace(['.', ','], '', $rm[1]);
        }

        if (preg_match('/\[DISTINCT_MAP_JSON\]\s*(\{.*\})/', $output, $dm)) {
            $parsedMap = json_decode($dm[1], true);
            if (is_array($parsedMap) && isset($parsedMap['distinct_map'])) {
                session(['import_distinct_values' => $parsedMap['distinct_map']]);
            }
        }

        session([
            'uploaded_headers' => $uploadedHeaders,
            'active_dataset_file' => $fileName,
            'uploaded_file_metrics' => [
                'original_name' => $fileName,
                'file_size_formatted' => DtsenImportService::formatBytes($fileSize),
                'file_size_bytes' => $fileSize,
                'total_headers' => count($uploadedHeaders),
                'mapped_variables' => count($uploadedHeaders),
                'uploaded_at' => date('Y-m-d H:i:s'),
            ]
        ]);
        \Illuminate\Support\Facades\Cache::forever('active_dataset_file', $fileName);
        @file_put_contents(database_path('active_dataset.json'), json_encode([
            'active_dataset_file' => $fileName,
            'total_rows' => $actualRows > 0 ? $actualRows : ($fileSize ?? 0),
            'imported_at' => date('Y-m-d H:i:s')
        ]));
    }

    /**
     * Handler Impor File CSV / XLS / XLSX Standard (100% Python Powered for CSV)
     */
    public function importFile(Request $request)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');
        $request->validate([
            'file' => 'required|file'
        ]);

        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        $originalName = $file->getClientOriginalName();
        $fileSize = $file->getSize();

        $pyBin = $this->getPythonBinary();
        if (in_array($extension, ['csv', 'txt', 'dbf']) && $pyBin) {
            $pyScript = base_path('scratch/fast_import.py');
            $dbPath = database_path('dataset.duckdb');
            if (file_exists($pyScript)) {
                $cmd = "{$pyBin} " . escapeshellarg($pyScript) . " " . escapeshellarg($file->getRealPath()) . " " . escapeshellarg($dbPath) . " " . escapeshellarg($originalName) . " 2>&1";
                $startT = microtime(true);
                $output = shell_exec($cmd);
                $elapsedT = round(microtime(true) - $startT, 2);

                if ($output && str_contains($output, '[SUCCESS]')) {
                    $this->processImportOutput($output, $originalName, $fileSize);
                    return redirect()->route('dtsen.index')->with('success', "Berhasil mengimpor berkas '{$originalName}' dalam {$elapsedT} detik.");
                } else {
                    \Illuminate\Support\Facades\Log::error('[DTSEN UPLOAD ERROR]', ['output' => $output]);
                }
            }
        }

        try {
            $result = DtsenImportService::parseAndImportFile($file->getRealPath(), $extension, $originalName, $fileSize);
            session(['active_dataset_file' => $originalName]);
            \Illuminate\Support\Facades\Cache::forever('active_dataset_file', $originalName);
            @file_put_contents(database_path('active_dataset.json'), json_encode([
                'active_dataset_file' => $originalName,
                'total_rows' => $result['total_rows'] ?? 0,
                'imported_at' => date('Y-m-d H:i:s')
            ]));
            return redirect()->route('dtsen.index')->with('success', "Berhasil mengimpor & kalkulasi " . number_format($result['total_rows']) . " baris data! ({$result['inserted']} baru, {$result['updated']} diperbarui, {$result['invalid']} terdeteksi warning/critical).");
        } catch (\Exception $e) {
            return redirect()->route('dtsen.index')->with('error', "Gagal mengimpor file: " . $e->getMessage());
        }
    }

    /**
     * Handler Impor File Chunked Stream (100% Python Powered)
     */
    public function importChunk(Request $request)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');
        try {
            $fileId = $request->input('file_id');
            $chunkIndex = (int)$request->input('chunk_index');
            $totalChunks = (int)$request->input('total_chunks');
            $fileName = $request->input('file_name');
            $fileSize = (int)$request->input('file_size');
            $chunkFile = $request->file('chunk');

            if (empty($fileId) || !$chunkFile) {
                return response()->json(['success' => false, 'message' => 'Chunk data tidak valid.'], 400);
            }

            $tempDir = storage_path('app/temp_imports');
            if (!file_exists($tempDir)) {
                @mkdir($tempDir, 0777, true);
            }

            $tempPath = $tempDir . '/' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', $fileId) . '.tmp';
            
            // Append chunk stream
            $chunkContent = file_get_contents($chunkFile->getRealPath());
            file_put_contents($tempPath, $chunkContent, FILE_APPEND);

            // Jika ini chunk terakhir, proses impor file utuh
            if ($chunkIndex >= $totalChunks - 1) {
                $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) ?: 'csv';
                try {
                    $pyBin = $this->getPythonBinary();
                    if (in_array($extension, ['csv', 'txt', 'dbf']) && $pyBin) {
                        $pyScript = base_path('scratch/fast_import.py');
                        $dbPath = database_path('dataset.duckdb');
                        if (file_exists($pyScript)) {
                            $cmd = "{$pyBin} " . escapeshellarg($pyScript) . " " . escapeshellarg($tempPath) . " " . escapeshellarg($dbPath) . " " . escapeshellarg($fileName) . " 2>&1";
                            $startT = microtime(true);
                            $output = shell_exec($cmd);
                            $elapsedT = round(microtime(true) - $startT, 2);
                            @unlink($tempPath);

                            if ($output && str_contains($output, '[SUCCESS]')) {
                                $this->processImportOutput($output, $fileName, $fileSize);
                                return response()->json([
                                    'success' => true,
                                    'is_complete' => true,
                                    'message' => "Berhasil mengimpor data dalam {$elapsedT} detik."
                                ]);
                            }
                        }
                    }

                    $result = DtsenImportService::parseAndImportFile($tempPath, $extension, $fileName, $fileSize);
                    @unlink($tempPath);
                    return response()->json([
                        'success' => true,
                        'is_complete' => true,
                        'message' => "Berhasil mengimpor & kalkulasi " . number_format($result['total_rows']) . " baris data! ({$result['invalid']} temuan warning/critical)."
                    ]);
                } catch (\Throwable $e) {
                    @unlink($tempPath);
                    return response()->json(['success' => false, 'message' => "Gagal mengimpor file: " . $e->getMessage()], 500);
                }
            }

            return response()->json([
                'success' => true,
                'is_complete' => false,
                'progress' => round((($chunkIndex + 1) / $totalChunks) * 100, 1)
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => "Gagal memproses chunk upload: " . $e->getMessage()], 500);
        }
    }

    /**
     * Handler Impor Berkas dari Folder src-dtsen / Disk Lokal (Python High-Speed Engine)
     */
    public function importLocalPath(Request $request, ?string $jobId = null)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');
        $selectedFile = trim($request->input('selected_file'));
        $localPath = trim($request->input('local_path'));
        
        $targetFile = !empty($selectedFile) ? $selectedFile : $localPath;

        if (empty($targetFile)) {
            $msg = 'Harap pilih berkas data dari folder src-dtsen.';
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 400);
            }
            return redirect()->route('dtsen.index')->with('error', $msg);
        }

        // Resolusi jalur file ke folder src-dtsen atau base_path
        $fullPath = null;

        // 1. Cek di folder src-dtsen
        $srcPath = base_path('src-dtsen/' . ltrim($targetFile, '/\\'));
        if (file_exists($srcPath) && is_file($srcPath)) {
            $fullPath = $srcPath;
        } elseif (file_exists($targetFile) && is_file($targetFile)) {
            $fullPath = $targetFile;
        } elseif (file_exists(base_path($targetFile)) && is_file(base_path($targetFile))) {
            $fullPath = base_path($targetFile);
        }

        if (!$fullPath || !file_exists($fullPath)) {
            $msg = "Berkas '{$targetFile}' tidak ditemukan di folder src-dtsen. Pastikan berkas sudah dipindahkan ke folder src-dtsen/.";
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 404);
            }
            return redirect()->route('dtsen.index')->with('error', $msg);
        }

        $extension = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION)) ?: 'csv';
        $fileName = basename($fullPath);
        $fileSize = filesize($fullPath);

        if ($jobId === null && $request->expectsJson() && in_array($extension, ['csv', 'txt', 'dbf'])
            && $selectedFile === $fileName && is_file(base_path('src-dtsen/' . $fileName))) {
            try {
                $id = DatasetImportJob::enqueue($fileName);
                return response()->json(['success' => true, 'job_id' => $id], 202);
            } catch (\Throwable $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
            }
        }

        self::logActivity('INFO', "Memulai pemrosesan & injeksi dataset 'src-dtsen/{$fileName}' (" . DtsenImportService::formatBytes($fileSize) . ")...");

        // Jika berkas adalah arsip .ZIP, ekstrak langsung ke src-dtsen, latih codebook, dan muat dataset utama!
        if ($extension === 'zip') {
            $zipMsg = null;
            $zipRes = $this->processZipArchive($fullPath, $zipMsg);
            if ($zipRes['success']) {
                self::logActivity('SUCCESS', $zipMsg);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'message' => $zipMsg,
                        'data' => $zipRes
                    ]);
                }
                return redirect()->route('dtsen.data')->with('success', $zipMsg);
            } else {
                $errMsg = "Gagal mengekstrak berkas ZIP '{$fileName}': " . ($zipMsg ?: 'Terjadi kesalahan tidak terduga.');
                self::logActivity('ERROR', $errMsg);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json(['success' => false, 'message' => $errMsg], 500);
                }
                return redirect()->route('dtsen.data')->with('error', $errMsg);
            }
        }

        // Impor CSV/TXT/DBF melalui engine DuckDB.
        $pyBin = $this->getPythonBinary();
        if (in_array($extension, ['csv', 'txt', 'dbf']) && $pyBin) {
            $pyScript = base_path('scratch/fast_import.py');
            $dbPath = database_path('dataset.duckdb');
            if (file_exists($pyScript)) {
                $cmd = "{$pyBin} " . escapeshellarg($pyScript) . " " . escapeshellarg($fullPath) . " " . escapeshellarg($dbPath) . " " . escapeshellarg($fileName) . " 2>&1";
                $startT = microtime(true);
                if ($jobId !== null) {
                    $stdout = tmpfile();
                    $stderr = tmpfile();
                    if (!$stdout || !$stderr) throw new \RuntimeException('Berkas sementara impor gagal dibuat.');
                    putenv('PADU_IMPORT_JOB_ID=' . $jobId);
                    try {
                        $process = proc_open([trim($pyBin, '"'), $pyScript, $fullPath, $dbPath, $fileName],
                            [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
                             1 => $stdout, 2 => $stderr], $pipes, null, null, ['bypass_shell' => true]);
                    } finally {
                        putenv('PADU_IMPORT_JOB_ID');
                    }
                    if (!is_resource($process)) throw new \RuntimeException('Proses Python gagal dijalankan.');
                    while (proc_get_status($process)['running']) {
                        if (DatasetImportJob::cancelled($jobId)) {
                            proc_terminate($process);
                            proc_close($process);
                            fclose($stdout);
                            fclose($stderr);
                            foreach (['', '.wal'] as $suffix) {
                                @unlink(database_path('dataset_incoming_' . $jobId . '.duckdb' . $suffix));
                            }
                            return response()->json(['success' => false, 'cancelled' => true,
                                'message' => 'Permintaan pembatalan impor diproses.']);
                        }
                        usleep(200000);
                    }
                    proc_close($process);
                    rewind($stdout);
                    rewind($stderr);
                    $output = stream_get_contents($stdout) . stream_get_contents($stderr);
                    fclose($stdout);
                    fclose($stderr);
                } else {
                    $output = shell_exec($cmd);
                }
                $elapsedT = round(microtime(true) - $startT, 2);

                if ($output && str_contains($output, '[SUCCESS]')) {
                    $this->processImportOutput($output, $fileName, $fileSize);

                    $rowCountStr = '';
                    if (preg_match('/Impor\s+([0-9.,]+)\s+baris/', $output, $matches)) {
                        $rowCountStr = $matches[1];
                    }

                    $rowMsg = !empty($rowCountStr) ? "{$rowCountStr} baris data" : "data";
                    $successMsg = "Berhasil mengimpor {$rowMsg} dari 'src-dtsen/{$fileName}' dalam {$elapsedT} detik.";
                    self::logActivity('SUCCESS', $successMsg);

                    if ($request->ajax() || $request->wantsJson()) {
                        return response()->json([
                            'success' => true,
                            'message' => $successMsg
                        ]);
                    }

                    return redirect()->route('dtsen.index')->with('success', $successMsg);
                } else {
                    $errMsg = "Gagal memproses berkas dengan High-Speed Python Engine: " . ($output ?: 'Proses terhenti tanpa respon.');
                    self::logActivity('ERROR', $errMsg);
                    if ($fileSize > 20 * 1024 * 1024) {
                        if ($request->ajax() || $request->wantsJson()) {
                            return response()->json(['success' => false, 'message' => $errMsg], 500);
                        }
                        return redirect()->route('dtsen.index')->with('error', $errMsg);
                    }
                }
            }
        }

        try {
            $result = DtsenImportService::parseAndImportFile($fullPath, $extension, $fileName, $fileSize);
            session(['active_dataset_file' => $fileName]);
            \Illuminate\Support\Facades\Cache::forever('active_dataset_file', $fileName);
            @file_put_contents(database_path('active_dataset.json'), json_encode([
                'active_dataset_file' => $fileName,
                'total_rows' => $result['total_rows'] ?? 0,
                'imported_at' => date('Y-m-d H:i:s')
            ]));
            $msg = "Berhasil mengimpor & kalkulasi " . number_format($result['total_rows']) . " baris data dari folder 'src-dtsen/{$fileName}'! ({$result['invalid']} temuan warning/critical).";
            self::logActivity('SUCCESS', $msg);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => true, 'message' => $msg]);
            }
            return redirect()->route('dtsen.index')->with('success', $msg);
        } catch (\Throwable $e) {
            $msg = "Gagal mengimpor berkas dari folder src-dtsen: " . $e->getMessage();
            self::logActivity('ERROR', $msg);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 500);
            }
            return redirect()->route('dtsen.index')->with('error', $msg);
        }
    }

    /**
     * Download Template Sample CSV / Excel (Lengkap dengan Sheet Kamus Variabel Metadata)
     */
    public function downloadTemplate(Request $request)
    {
        $format = strtolower($request->query('format', 'xlsx')); // xlsx atau csv

        if ($format === 'csv') {
            $csvContent = DtsenImportService::generateSampleCsvContent();
            return response($csvContent, 200, [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => 'attachment; filename="template_dtsen_2026.csv"',
            ]);
        }

        return DtsenImportService::generateExcelTemplateResponse($format);
    }

    /**
     * Export Data DTSEN (.CSV / .XLSX Langsung ke Folder src-export/ via High-Speed Python Engine)
     */
    public function exportCsv(Request $request)
    {
        // Keep the legacy route while sending every dataset export through the
        // same Python/DuckDB path used by the filtered export page.
        return $this->exportSearch($request);
    }

    /**
     * Export Laporan Audit Baris Data Error / Warning (.csv) Langsung ke Folder src-export/
     */
    public function exportErrors()
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        self::logActivity('INFO', "Memulai ekspor Laporan Audit Kualitas Data (Baris Critical Error)...");

        $pyScript = base_path('scratch/fast_export.py');
        $dbPath = database_path('database.sqlite');
        $exportDir = base_path('src-export');

        if (!file_exists($exportDir)) {
            @mkdir($exportDir, 0777, true);
        }

        $pyBin = $this->getPythonBinary();
        if (file_exists($pyScript) && $pyBin) {
            $cmd = "{$pyBin} " . escapeshellarg($pyScript) . " " . escapeshellarg($dbPath) . " " . escapeshellarg($exportDir) . " " . escapeshellarg('errors_only') . " " . escapeshellarg('{}') . " 2>&1";
            $startT = microtime(true);
            $output = shell_exec($cmd);
            $elapsedT = round(microtime(true) - $startT, 2);

            if (str_contains($output, '[EXPORT_SUCCESS]')) {
                $fileName = '';
                $rowCountStr = '';
                $sizeStr = '';

                if (preg_match('/\[EXPORT_SUCCESS\]\s*([^\s|]+)\s*\|\s*([^|]+?)\s*\|\s*([^|]+?)(?:\s*\||$)/', $output, $matches)) {
                    $fileName = trim($matches[1]);
                    $rowCountStr = trim(str_ireplace('baris', '', $matches[2]));
                    $sizeStr = trim($matches[3]);
                }
                
                $succMsg = "🟢 Laporan Audit Kualitas Data ({$rowCountStr} baris) berhasil diekspor ke 'src-export/{$fileName}' ({$sizeStr}) dalam {$elapsedT} detik.";
                self::logActivity('SUCCESS', $succMsg);
                return redirect()->route('dtsen.index')->with('success', $succMsg);
            } else {
                $errMsg = "Gagal mengekspor Laporan Audit Data: " . substr($output, 0, 200);
                self::logActivity('ERROR', $errMsg);
                return redirect()->route('dtsen.index')->with('error', $errMsg);
            }
        }

        self::logActivity('ERROR', "Script Python fast_export.py tidak ditemukan.");
        return redirect()->route('dtsen.index')->with('error', "Script Python fast_export.py tidak ditemukan.");
    }

    /**
     * Preview Single Individu & Aset KK Detail Modal
     */
    public function preview($id)
    {
        $duckPreview = $this->runDuckDbQuery('preview', ['id' => (int)$id]);
        $row = $duckPreview['item'] ?? null;

        if (!$row) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan.'], 404);
        }

        $nik = (string)($row['nomor_induk_kependudukan'] ?? $row['nik'] ?? '-');
        $nama = (string)($row['nama'] ?? $row['nama_lengkap'] ?? '-');
        $maskedNik = strlen($nik) >= 8 ? (substr($nik, 0, 4) . '********' . substr($nik, -4)) : '****************';
        $maskedNama = strlen($nama) >= 2 ? (substr($nama, 0, 2) . str_repeat('*', max(1, strlen($nama) - 2))) : '***';

        $qualityIssues = $row['quality_issues'] ?? [];
        if (is_string($qualityIssues)) {
            $qualityIssues = json_decode($qualityIssues, true) ?: [$qualityIssues];
        }

        $kk = (string)($row['nomor_kartu_keluarga'] ?? $row['no_kk'] ?? $row['kk'] ?? '-');
        $maskedKk = strlen($kk) >= 8 ? (substr($kk, 0, 4) . '********' . substr($kk, -4)) : '****************';

        // Terjemahkan nilai-nilai kode numerik menjadi teks manusiawi menggunakan MetadataTranslatorService
        $rawJk = $row['jenis_kelamin'] ?? null;
        $transJk = \App\Services\MetadataTranslatorService::translate('jenis_kelamin', $rawJk);

        $rawHub = $row['status_hubungan_keluarga'] ?? null;
        $transHub = \App\Services\MetadataTranslatorService::translate('status_hubungan_keluarga', $rawHub);

        $rawKerja = $row['status_bekerja'] ?? null;
        $transKerja = \App\Services\MetadataTranslatorService::translate('status_bekerja', $rawKerja);

        $rawLantai = $row['jenis_lantai_terluas'] ?? null;
        $transLantai = \App\Services\MetadataTranslatorService::translate('jenis_lantai_terluas', $rawLantai);

        $rawAtap = $row['jenis_atap_terluas'] ?? null;
        $transAtap = \App\Services\MetadataTranslatorService::translate('jenis_atap_terluas', $rawAtap);

        // Ambil rincian lengkap seluruh variabel & terjemahannya untuk modal detail
        $columnsMap = self::getOfficialIndividuVariables() + self::getOfficialKeluargaVariables();
        $allFields = \App\Services\MetadataTranslatorService::getAllFieldsDetailed($row, $columnsMap);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $row['id'] ?? $id,
                'nik' => $nik,
                'masked_nik' => $maskedNik,
                'nama' => $nama,
                'masked_nama' => $maskedNama,
                'nomor_kartu_keluarga' => $kk,
                'masked_nomor_kartu_keluarga' => $maskedKk,
                'jenis_kelamin' => $transJk ? "{$transJk} (Kode: {$rawJk})" : ($rawJk ?: '-'),
                'tanggal_lahir' => $row['tanggal_lahir'] ?? '-',
                'usia' => ($row['usia'] ?? '-') . ' Tahun',
                'status_hubungan' => $transHub ? "{$transHub} (Kode: {$rawHub})" : ($rawHub ?: '-'),
                'status_bekerja' => $transKerja ? "{$transKerja} (Kode: {$rawKerja})" : ($rawKerja ?: '-'),
                'quality_status' => $row['quality_status'] ?? 'Valid',
                'quality_issues' => $qualityIssues ?: [],
                'all_fields' => $allFields,
                'keluarga' => [
                    'desil_nasional' => $row['desil_nasional'] ?? $row['desil'] ?? '-',
                    'provinsi' => $row['provinsi'] ?? '-',
                    'kabupaten_kota' => $row['kabupaten_kota'] ?? '-',
                    'kecamatan' => $row['kecamatan'] ?? '-',
                    'alamat' => $row['alamat'] ?? '-',
                    'jenis_lantai' => $transLantai ? "{$transLantai} (Kode: {$rawLantai})" : ($rawLantai ?: '-'),
                    'jenis_atap' => $transAtap ? "{$transAtap} (Kode: {$rawAtap})" : ($rawAtap ?: '-'),
                    'jumlah_ternak_sapi' => $row['jumlah_ternak_sapi'] ?? 0,
                    'jumlah_ternak_kambing' => $row['jumlah_ternak_kambing_domba'] ?? 0,
                ]
            ]
        ]);
    }

    /**
     * Generate Data Demo DTSEN
     */
    public function generateDemo()
    {
        $count = DtsenImportService::generateDemoData(100);
        session(['active_dataset_file' => 'demo_dtsen_sample.csv']);
        \Illuminate\Support\Facades\Cache::forever('active_dataset_file', 'demo_dtsen_sample.csv');
        return redirect()->route('dtsen.index')->with('success', "Berhasil membuat {$count} data demo (100 baris, 4 anomali realistis untuk pemeriksaan QC).");
    }

    /**
     * Eksekusi pembersihan total dataset dari sistem (DuckDB, JSON active, cache & session)
     */
    public static function executeDataPurge(): void
    {
        self::logActivity('WARNING', 'Pembersihan total dataset (Data Purge) dijalankan. Menghapus dataset DuckDB.');

        $duckPath = database_path('dataset.duckdb');
        $activeJson = database_path('active_dataset.json');
        // Removing the closed database avoids dropping and checkpointing every table.
        if (file_exists($duckPath) && !@unlink($duckPath)) {
            throw new \RuntimeException('Database masih digunakan. Tunggu proses selesai lalu coba lagi.');
        }
        if (is_file($duckPath . '.wal')) @unlink($duckPath . '.wal');
        if (file_exists($activeJson)) {
            @unlink($activeJson);
        }
        // Keep source-file hashes so refreshing does not rehash large uploads.

        // 3. Bersihkan Cache & Session
        try {
            \Illuminate\Support\Facades\Cache::forget('active_dataset_file');
            \Illuminate\Support\Facades\Cache::forget('active_columns_map');
            \Illuminate\Support\Facades\Cache::forget('dataset_summary_stats');
        } catch (\Throwable $e) {}

        if (session()) {
            session([
                'uploaded_headers' => null, 
                'uploaded_file_metrics' => null, 
                'dataset_summary_stats' => null, 
                'import_distinct_values' => null,
                'active_dataset_file' => null
            ]);
        }

        self::logActivity('SUCCESS', 'Dataset aktif berhasil dikosongkan secara total.');
    }

    /**
     * Clear / Reset Data Sistem (Kosongkan seluruh data yang sedang ditampilkan)
     */
    public function clearData()
    {
        try {
            return DatasetImportJob::synchronized(function () {
                if ($id = DatasetImportJob::active()) {
                    DatasetImportJob::requestCancel($id);
                    return redirect()->route('dtsen.data')->with('warning',
                        'Pembatalan impor diminta. Setelah proses berhenti, kosongkan data kembali.');
                }
                self::executeDataPurge();
                return redirect()->route('dtsen.data')->with('success', 'Data aktif berhasil dikosongkan. Berkas asli tetap tersimpan.');
            });
        } catch (\Throwable $e) {
            return redirect()->route('dtsen.data')->with('error', $e->getMessage());
        }
    }

    /**
     * Catat log aktivitas sistem ke file storage/logs/dtsen_activity.log
     */
    public static function logActivity(string $level, string $message, array $context = []): void
    {
        try {
            $logDir = storage_path('logs');
            if (!file_exists($logDir)) {
                @mkdir($logDir, 0777, true);
            }
            $logFile = $logDir . '/dtsen_activity.log';
            $timestamp = date('Y-m-d H:i:s');

            // Pencegahan Spam Duplikasi: Cek apakah baris log terakhir memiliki pesan yang sama persis
            if (file_exists($logFile) && filesize($logFile) > 0) {
                $handle = @fopen($logFile, 'rb');
                if ($handle) {
                    fseek($handle, -min(8192, filesize($logFile)), SEEK_END);
                    $lines = preg_split('/\r?\n/', trim(stream_get_contents($handle)));
                    fclose($handle);
                    if (str_contains(end($lines) ?: '', "] " . $message)) return;
                }
            }

            $ctxStr = !empty($context) ? ' ' . json_encode($context, JSON_UNESCAPED_SLASHES) : '';
            $line = "[{$timestamp}] [" . strtoupper($level) . "] {$message}{$ctxStr}" . PHP_EOL;
            file_put_contents($logFile, $line, FILE_APPEND);
            \Illuminate\Support\Facades\Log::info("[DTSEN_ACTIVITY] {$message}", $context);
        } catch (\Throwable $e) {}
    }

    /**
     * Batalkan proses injeksi / impor data ke database jika mengalami hang atau ingin dihentikan pengguna.
     */
    public function cancelImport(Request $request)
    {
        try {
            return DatasetImportJob::synchronized(function () use ($request) {
                $id = DatasetImportJob::active();
                if (!$id || ($request->input('job_id') && $request->input('job_id') !== $id)) {
                    return response()->json(['success' => false, 'message' => 'Tidak ada impor aktif untuk dibatalkan.'], 409);
                }
                DatasetImportJob::requestCancel($id);
                return response()->json(['success' => true, 'job_id' => $id, 'message' => 'Pembatalan diminta.']);
            });

        } catch (\Throwable $e) {
            self::logActivity('ERROR', 'Gagal membatalkan proses injeksi: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal membatalkan impor: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Ambil daftar log aktivitas sistem realtime untuk ditampilkan di UI Web
     */
    public function getLogs(Request $request)
    {
        if (!$request->wantsJson() && !$request->ajax()) {
            return redirect()->route('dtsen.activity-logs');
        }

        $logFile = storage_path('logs/dtsen_activity.log');
        $logs = [];

        if (file_exists($logFile)) {
            $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $lines = array_slice($lines, -300);

            foreach ($lines as $idx => $line) {
                if (preg_match('/^\[(.*?)\]\s*\[(.*?)\]\s*(.*)$/', $line, $m)) {
                    $logs[] = [
                        'id' => $idx + 1,
                        'timestamp' => $m[1],
                        'level' => strtoupper(trim($m[2])),
                        'message' => trim($m[3]),
                    ];
                } else {
                    $logs[] = [
                        'id' => $idx + 1,
                        'timestamp' => date('Y-m-d H:i:s'),
                        'level' => 'INFO',
                        'message' => $line,
                    ];
                }
            }
        } else {
            self::logActivity('INFO', 'Sistem PADU Analytics beroperasi dalam mode 100% Offline.');
            return $this->getLogs($request);
        }

        return response()->json([
            'success' => true,
            'total' => count($logs),
            'logs' => array_reverse($logs)
        ]);
    }

    /**
     * Halaman Utama Log Aktivitas Sistem (Dialihkan ke Folder Berkas Teks logs-transaksi/)
     */
    public function activityLogsPage(Request $request)
    {
        return redirect()->route('dtsen.index')->with('info', 'Catatan aktivitas dan riwayat transaksi sistem kini otomatis disimpan dalam format berkas teks (.txt) di folder "logs-transaksi/" setiap kali aplikasi ditutup.');
    }

    /** Finalisasi log saat launcher lokal ditutup; dataset tidak dihapus. */
    public function closeSessionApi(Request $request)
    {
        if (!in_array($request->ip(), ['127.0.0.1', '::1'], true)) {
            abort(403, 'Endpoint penutupan sesi hanya dapat dipanggil dari komputer lokal.');
        }

        $logFile = \App\Services\TransactionLogger::finalizeSession();
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
        return response()->json([
            'success' => true,
            'message' => 'Sesi berhasil ditutup dan log transaksi disimpan. Dataset tetap tersimpan.',
            'log_file' => $logFile,
        ]);
    }

    /**
     * Unduh Berkas Log Aktivitas Sistem
     */
    public function downloadLogs()
    {
        $logFile = storage_path('logs/dtsen_activity.log');
        if (!file_exists($logFile)) {
            self::logActivity('INFO', 'Sistem PADU Analytics beroperasi dalam mode 100% Offline.');
        }
        $fileName = 'dtsen_activity_log_' . date('Y-m-d_H-i-s') . '.txt';
        return response()->download($logFile, $fileName, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    public function clearLogs(Request $request)
    {
        $logFile = storage_path('logs/dtsen_activity.log');
        if (file_exists($logFile)) {
            @unlink($logFile);
        }
        self::logActivity('INFO', 'Log aktivitas sistem telah dibersihkan oleh pengguna.');

        if (!$request->wantsJson() && !$request->ajax()) {
            return redirect()->route('dtsen.activity-logs')->with('success', 'Seluruh catatan log aktivitas sistem berhasil dibersihkan.');
        }

        return response()->json([
            'success' => true,
            'message' => 'Log aktivitas sistem berhasil dibersihkan.'
        ]);
    }

    /**
     * Ambil Status Progress Realtime Impor Data & Estimasi Sisa Waktu (ETA)
     */
    public function getImportProgress(Request $request)
    {
        $job = null;
        if ($request->filled('job_id')) {
            try {
                $job = DatasetImportJob::statusForClient($request->input('job_id'));
            } catch (\Throwable $e) {
                return response()->json(['status' => 'failed', 'message' => 'ID impor tidak valid.'], 400);
            }
            if (!$job) return response()->json(['status' => 'failed', 'message' => 'Impor tidak ditemukan.'], 404);
            if (in_array($job['status'], ['completed', 'failed', 'cancelled', 'queued'])) {
                return response()->json($job);
            }
        }
        $progFile = base_path('scratch/import_progress.json');
        if (file_exists($progFile)) {
            $content = file_get_contents($progFile);
            $data = json_decode($content, true);
            if (is_array($data)) {
                if ($job) {
                    if (($data['updated_at'] ?? 0) < ($job['created_at'] ?? 0)) $data = [];
                    if (($data['percent'] ?? 0) >= 100) {
                        $data['percent'] = 99;
                        $data['message'] = 'Memeriksa metadata dan kualitas data...';
                    }
                    return response()->json(array_merge($data, $job));
                }
                return response()->json($data);
            }
        }
        if ($job) return response()->json($job);
        return response()->json([
            'percent' => 0,
            'message' => 'Menyiapkan pemrosesan berkas...',
            'eta_seconds' => 0
        ]);
    }

    /**
     * Helper Eksekusi Query Instant DuckDB OLAP Engine
     */
    public function columnOptions(Request $request)
    {
        $column = $request->validate(['column' => ['required', 'string', 'max:200']])['column'];
        $db = database_path('dataset.duckdb');
        if (!is_file($db)) return response()->json(['values' => []]);
        $key = 'dtsen.column-options.v1.' . hash('sha256', filemtime($db) . ':' . filesize($db) . ':' . $column);
        $values = \Illuminate\Support\Facades\Cache::remember($key, now()->addDay(), function () use ($column) {
            $result = $this->runDuckDbQuery('distinct_values', ['columns' => [$column]]);
            return $result['distinct_map'][$column] ?? [];
        });
        return response()->json(['values' => $values]);
    }

    private function runDuckDbQuery(string $mode, array $params = [], ?callable $progress = null)
    {
        $pyBin = $this->getPythonBinary();
        $pyScript = base_path('scratch/fast_duckdb.py');
        $dbPath = database_path('database.sqlite');

        if (file_exists($pyScript) && $pyBin) {
            $jsonParams = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($jsonParams === false) return null;
            $base64Params = base64_encode($jsonParams);
            $paramsArgument = $base64Params;
            $temporaryParamsPath = null;
            if (strlen($base64Params) > 6000) {
                $temporaryDirectory = storage_path('framework/cache');
                \Illuminate\Support\Facades\File::ensureDirectoryExists($temporaryDirectory);
                $temporaryParamsPath = tempnam($temporaryDirectory, 'padu-query-params-');
                if ($temporaryParamsPath === false || file_put_contents($temporaryParamsPath, $jsonParams, LOCK_EX) === false) {
                    if (is_string($temporaryParamsPath)) @unlink($temporaryParamsPath);
                    \Illuminate\Support\Facades\Log::error('Gagal menulis parameter query Python sementara.', ['mode' => $mode]);
                    return null;
                }
                $paramsArgument = '@' . $temporaryParamsPath;
            }

            try {
                $process = new \Symfony\Component\Process\Process([
                    trim($pyBin, '"'), $pyScript, $dbPath, $mode, $paramsArgument,
                ]);
                $process->setTimeout(null);
                if ($progress && !empty($params['progress_path'])) {
                    $process->start();
                    $last = '';
                    while ($process->isRunning()) {
                        $state = @file_get_contents($params['progress_path']);
                        if ($state && $state !== $last) {
                            $event = json_decode($state, true);
                            if (is_array($event)) {
                                $progress(['type' => 'progress'] + $event);
                                $last = $state;
                            }
                        }
                        usleep(250000);
                    }
                } else {
                    $process->run();
                }
                $output = $process->getOutput() . $process->getErrorOutput();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Eksekusi query Python gagal.', [
                    'mode' => $mode, 'message' => $e->getMessage(),
                ]);
                return null;
            } finally {
                if ($temporaryParamsPath && is_file($temporaryParamsPath)) @unlink($temporaryParamsPath);
            }

            if ($mode === 'page_data' && preg_match('/\[DUCKDB_PAGE_RESULT\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            } elseif ($mode === 'distinct_values' && preg_match('/\[DUCKDB_DISTINCT_RESULT\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            } elseif ($mode === 'column_samples' && preg_match('/\[DUCKDB_COLUMN_SAMPLES\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            } elseif ($mode === 'kpi_metrics' && preg_match('/\[DUCKDB_KPI_RESULT\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            } elseif ($mode === 'top_bottom_5' && preg_match('/\[DUCKDB_RANKING_RESULT\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            } elseif ($mode === 'preview' && preg_match('/\[DUCKDB_PREVIEW_RESULT\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            } elseif ($mode === 'total_system_rows' && preg_match('/\[DUCKDB_COUNT_RESULT\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            } elseif ($mode === 'salary_breakdown' && preg_match('/\[DUCKDB_BREAKDOWN_RESULT\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            } elseif ($mode === 'export_search_csv' && preg_match('/\[DUCKDB_EXPORT_RESULT\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            } elseif (in_array($mode, ['aggregate_summary', 'aggregate_options'], true) && preg_match('/\[DUCKDB_AGGREGATE_RESULT\]\s*(\{.*\})/', $output, $m)) {
                return json_decode($m[1], true);
            }
            if ($mode === 'page_data' && is_file(database_path('dataset.duckdb'))) {
                \Illuminate\Support\Facades\Log::warning('Pembacaan tabel DuckDB gagal.', [
                    'output' => mb_substr((string) $output, 0, 2000),
                ]);
            }
        }
        return null;
    }

    /**
     * Cari perintah/path Python yang valid di sistem (support Portable Python, Windows, Linux, Mac).
     */
    private function getPythonBinary(): ?string
    {
        static $cachedPyBin = null;
        if ($cachedPyBin !== null) {
            return $cachedPyBin;
        }

        if ($envPy = env('PYTHON_BINARY')) {
            return $cachedPyBin = $envPy;
        }

        $candidates = [];

        // 1. Cek Portable Python lokal di folder proyek
        $localPy = base_path('python/python.exe');
        if (file_exists($localPy)) {
            $candidates[] = '"' . $localPy . '"';
        }

        // 2. Command standar
        $candidates = array_merge($candidates, ['python', 'py', 'python3']);

        // 3. Path populer Python di Windows jika tidak ada di System PATH
        $userProfile = getenv('USERPROFILE') ?: getenv('HOME');
        if ($userProfile) {
            foreach (range(12, 8, -1) as $ver) {
                $candidates[] = "{$userProfile}\\AppData\\Local\\Programs\\Python\\Python3{$ver}\\python.exe";
            }
        }
        foreach (range(12, 8, -1) as $ver) {
            $candidates[] = "C:\\Python3{$ver}\\python.exe";
        }

        foreach ($candidates as $bin) {
            $escaped = (str_starts_with($bin, '"') || (!str_contains($bin, ' ') && !str_contains($bin, '\\'))) ? $bin : '"' . $bin . '"';
            $out = @shell_exec("{$escaped} --version 2>&1");
            if ($out && preg_match('/Python\s+3\./i', $out)) {
                // Verifikasi modul duckdb
                $duckCheck = @shell_exec("{$escaped} -c \"import duckdb\" 2>&1");
                if ($duckCheck && str_contains($duckCheck, 'ModuleNotFoundError')) {
                    // Otomatis install duckdb jika belum ada
                    @shell_exec("{$escaped} -m pip install duckdb 2>&1");
                }
                return $cachedPyBin = $escaped;
            }
        }

        return null;
    }
}


