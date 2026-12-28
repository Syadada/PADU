<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class BastMetadataQualityService
{
    private static string $rulesFilePath = 'bast_metadata/active_rules.json';
    private static string $defaultExcelPath = 'bast_metadata/Versi_3_2026_Lampiran_BAST_Metadata_DTSEN.xlsx';

    /**
     * Dapatkan aturan metadata BAST aktif
     */
    public static function getActiveRules(): array
    {
        return OfficialMetadataCatalog::mergedActiveRules();
    }

    /**
     * Dapatkan informasi ringkas versi metadata aktif
     */
    public static function getVersionInfo(): array
    {
        $rules = self::getActiveRules();
        $storagePath = storage_path('app/' . self::$rulesFilePath);
        $registryPath = storage_path('app/bast_metadata/variable_registry.json');
        $lastModified = file_exists($storagePath) ? date('d/m/Y H:i:s', filemtime($storagePath)) : date('d/m/Y H:i:s');

        $totalLearned = 0;
        $totalOfficial = 0;
        if (file_exists($registryPath)) {
            try {
                $reg = json_decode(file_get_contents($registryPath), true);
                if (!empty($reg['variables'])) {
                    foreach ($reg['variables'] as $v) {
                        if (($v['source'] ?? '') === 'dataset_auto_learned' || !empty($v['is_new'])) {
                            $totalLearned++;
                        } else {
                            $totalOfficial++;
                        }
                    }
                }
            } catch (\Throwable $e) {}
        }

        return [
            'version' => $rules['metadata_info']['version'] ?? '—',
            'title' => $rules['metadata_info']['title'] ?? 'Belum ada kamus aktif',
            'source' => $rules['metadata_info']['source'] ?? '—',
            'total_variables' => $rules['total_variables'] ?? 0,
            'total_keluarga' => $rules['total_keluarga_vars'] ?? 0,
            'total_anggota' => $rules['total_anggota_vars'] ?? 0,
            'total_extra' => $rules['total_extra_vars'] ?? $totalLearned,
            'total_auto_learned' => $totalLearned,
            'last_trained_at' => $rules['metadata_info']['parsed_at'] ?? $rules['parsed_at'] ?? $lastModified,
            'rules_file_size' => file_exists($storagePath) ? DtsenImportService::formatBytes(filesize($storagePath)) : '0 KB',
            'excel_exists' => file_exists(storage_path('app/' . self::$defaultExcelPath))
        ];
    }

    /**
     * Latih & perbarui aturan dari file Codebook/BAST (Excel/CSV/JSON) yang diunggah
     */
    public static function trainFromUploadedExcel(UploadedFile $file, ?string $customVersionName = null): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['xlsx', 'xls', 'ods', 'html', 'htm', 'csv', 'json'], true)) {
            throw new \InvalidArgumentException('Format berkas harus berupa spreadsheet (.xlsx, .xls, .ods, .html, .htm), CSV, atau JSON.');
        }

        $dir = storage_path('app/bast_metadata/uploads');
        File::ensureDirectoryExists($dir);
        $safeName = bin2hex(random_bytes(12)) . '.' . $ext;
        $targetPath = $file->move($dir, $safeName)->getPathname();
        return self::trainStoredMetadata($targetPath, $safeName, $customVersionName ?: $file->getClientOriginalName());
    }

    public static function trainFromLocalFile(string $path): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'xls', 'ods', 'html', 'htm', 'csv', 'json'], true) || !is_file($path)) {
            return ['success' => false, 'message' => 'Berkas kamus tidak didukung.'];
        }
        $dir = storage_path('app/bast_metadata/uploads');
        File::ensureDirectoryExists($dir);
        $safeName = bin2hex(random_bytes(12)) . '.' . $ext;
        $targetPath = $dir . DIRECTORY_SEPARATOR . $safeName;
        if (!File::copy($path, $targetPath)) {
            return ['success' => false, 'message' => 'Berkas kamus gagal disalin.'];
        }
        return self::trainStoredMetadata($targetPath, $safeName, basename($path));
    }

    private static function trainStoredMetadata(string $targetPath, string $safeName, string $title): array
    {
        $python = self::catalogPythonBinary();
        if (!$python) {
            File::delete($targetPath);
            return ['success' => false, 'message' => 'Python belum tersedia untuk training metadata.'];
        }

        $process = new \Symfony\Component\Process\Process([
            $python, base_path('scratch/train_metadata_catalog.py'), $targetPath,
            '--title', $title,
        ]);
        $process->setTimeout(180);
        $process->run();
        if (!$process->isSuccessful()) {
            File::delete($targetPath);
            return ['success' => false, 'message' => 'Training gagal. ' . trim($process->getErrorOutput())];
        }
        $rules = json_decode($process->getOutput(), true);
        if (!is_array($rules) || empty($rules['total_variables'])) {
            File::delete($targetPath);
            return ['success' => false, 'message' => 'Hasil training metadata kosong atau tidak dapat dibaca.'];
        }
        return ['success' => true, 'version' => $rules['metadata_info']['version'],
            'total_variables' => $rules['total_variables'], 'rules' => $rules, 'archived_file' => $safeName];
    }

    private static function catalogPythonBinary(): ?string
    {
        foreach ([getenv('PYTHON_BINARY') ?: null, base_path('.venv/Scripts/python.exe'),
            base_path('.venv/bin/python'), base_path('python/python.exe'), base_path('php/python.exe')] as $path) {
            if ($path && is_file($path)) return $path;
        }
        $finder = new \Symfony\Component\Process\ExecutableFinder();
        return $finder->find('python3') ?: $finder->find('python');
    }

    public static function checkActiveDataset(): array
    {
        $database = database_path('dataset.duckdb');
        $python = self::catalogPythonBinary();
        if (!is_file($database) || !$python) {
            return ['success' => false, 'message' => 'Dataset aktif atau Python belum tersedia.'];
        }
        $process = new \Symfony\Component\Process\Process([
            $python, base_path('scratch/check_metadata_catalog.py'), $database,
        ]);
        $process->setInput(json_encode(self::getActiveRules(), JSON_THROW_ON_ERROR));
        $process->setTimeout(180);
        $process->run();
        if (!$process->isSuccessful()) {
            return ['success' => false, 'message' => 'Pemeriksaan metadata gagal. ' . trim($process->getErrorOutput())];
        }
        $result = json_decode($process->getOutput(), true);
        return is_array($result) ? ['success' => true] + $result :
            ['success' => false, 'message' => 'Hasil pemeriksaan metadata tidak dapat dibaca.'];
    }

    public static function finalizeImportedMetadata(): void
    {
        try {
            $scan = self::scanAndLearnFromActiveDataset();
            if (empty($scan['success'])) \Illuminate\Support\Facades\Log::warning('Pemindaian metadata setelah impor gagal.', $scan);
            $check = self::checkActiveDataset();
            if (empty($check['success'])) \Illuminate\Support\Facades\Log::warning('Pemeriksaan metadata setelah impor gagal.', $check);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Pemrosesan metadata setelah impor gagal.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Jalankan scanner Python untuk membedah database DuckDB aktif dan mempelajari variabel baru
     */
    public static function scanAndLearnFromActiveDataset(): array
    {
        $duckFile = database_path('dataset.duckdb');
        if (!file_exists($duckFile)) {
            return [
                'success' => false,
                'message' => 'Berkas database dataset aktif (dataset.duckdb) belum dimuat.'
            ];
        }

        $pyScript = base_path('scratch/scan_metadata_catalog.py');
        $pyBin = self::catalogPythonBinary();

        if (!$pyBin) {
            return [
                'success' => false,
                'message' => 'Python runtime tidak ditemukan di server.'
            ];
        }

        $known = [];
        foreach (self::getActiveRules()['datasets'] as $dataset) {
            foreach ($dataset['variables'] ?? [] as $variable) {
                foreach (array_merge([$variable['key'] ?? ''], $variable['raw_aliases'] ?? []) as $key) {
                    $known[] = strtolower(trim((string)$key));
                }
            }
        }
        $process = new \Symfony\Component\Process\Process([$pyBin, $pyScript, $duckFile]);
        $process->setInput(json_encode(array_values(array_unique($known))));
        $process->setTimeout(180);
        $process->run();
        if (!$process->isSuccessful()) {
            return ['success' => false, 'message' => 'Pemindaian gagal. ' . trim($process->getErrorOutput())];
        }
        $rules = json_decode($process->getOutput(), true);
        if (!is_array($rules) || !isset($rules['total_variables'])) {
            return ['success' => false, 'message' => 'Hasil pemindaian tidak dapat dibaca.'];
        }
        $totalVars = (int)$rules['total_variables'];
        if ($totalVars > 0) {
            OfficialMetadataCatalog::archive('Hasil pindai ' . date('Y-m-d H:i:s'), 'Pindai dataset', date('Y'), 'dataset.duckdb', $rules);
            \App\Services\MetadataTranslatorService::clearCache();
        }

        return [
            'success' => true,
            'message' => 'Pemindaian selesai. Label hasil inferensi perlu dikonfirmasi pengguna.',
            'total_variables' => $totalVars,
            'output' => ''
        ];
    }

    /**
     * Jalankan parser Python untuk membedah Excel/CSV/JSON BAST ke JSON rules
     */
    public static function rebuildFromExcel(string $excelFullPath, ?string $versionNote = null): array
    {
        if (!file_exists($excelFullPath)) {
            return [
                'success' => false,
                'message' => 'Berkas codebook tidak ditemukan pada path: ' . $excelFullPath
            ];
        }

        $pyScript = base_path('scratch/metadata_trainer.py');
        $pyBin = self::getPythonBinary();

        if (!$pyBin) {
            return [
                'success' => false,
                'message' => 'Python runtime tidak ditemukan di server.'
            ];
        }

        $cmd = "{$pyBin} " . escapeshellarg($pyScript) . " " . escapeshellarg($excelFullPath);
        if ($versionNote) {
            $cmd .= " --version-note " . escapeshellarg($versionNote);
        }
        $cmd .= " 2>&1";
        $output = shell_exec($cmd);

        $rulesFile = storage_path('app/' . self::$rulesFilePath);
        if (file_exists($rulesFile)) {
            $data = json_decode(file_get_contents($rulesFile), true);
            return [
                'success' => true,
                'message' => 'Berhasil melatih dan mengekstrak aturan metadata BAST DTSEN.',
                'version' => $data['metadata_info']['version'] ?? 'Versi 3',
                'title' => $data['metadata_info']['title'] ?? '',
                'total_variables' => $data['total_variables'] ?? 0,
                'total_keluarga' => $data['total_keluarga_vars'] ?? 0,
                'total_anggota' => $data['total_anggota_vars'] ?? 0,
                'total_extra' => $data['total_extra_vars'] ?? 0,
                'output' => $output
            ];
        }

        return [
            'success' => false,
            'message' => 'Gagal memproses berkas Excel: ' . $output
        ];
    }

    /**
     * Evaluasi kualitas satu baris data berdasarkan kamus metadata BAST DTSEN aktif
     */
    public static function evaluateRow(array $row): array
    {
        $rules = self::getActiveRules();
        $issues = [];
        $status = 'Valid';

        // Index seluruh kamus aktif, termasuk metadata di luar keluarga.
        $varDict = [];
        foreach ($rules['datasets'] ?? [] as $dataset) {
            foreach ($dataset['variables'] ?? [] as $v) {
                foreach (array_merge([$v['key'] ?? ''], $v['raw_aliases'] ?? []) as $key) {
                    if ($key !== '') $varDict[strtolower(trim($key))] = $v;
                }
            }
        }

        // Resolusi input row ke canonical keys
        $cleanRow = [];
        foreach ($row as $k => $val) {
            $lowerKey = strtolower(trim((string)$k));
            $cleanRow[$lowerKey] = is_string($val) ? trim($val) : $val;
        }

        $hasPersonIdentity = (bool) array_intersect(array_keys($cleanRow), [
            'nomor_induk_kependudukan', 'nik', 'nomor_kartu_keluarga', 'no_kk', 'kk'
        ]);
        if ($hasPersonIdentity) {
        // 1. EVALUASI NIK (Nomor Induk Kependudukan)
        if (array_intersect(array_keys($cleanRow), ['nomor_induk_kependudukan', 'nik'])) {
        $nikVal = $cleanRow['nomor_induk_kependudukan'] ?? ($cleanRow['nik'] ?? null);
        if ($nikVal === null || $nikVal === '') {
            $status = 'Critical';
            $issues[] = '[CRITICAL] NIK kosong / belum terisi.';
        } else {
            $rawNik = trim((string)$nikVal);
            if (preg_match('/[\.,]/', $rawNik)) {
                $status = 'Critical';
                $issues[] = "[CRITICAL] NIK '{$nikVal}' tidak valid. Mengandung tanda titik atau koma (format desimal / cacat data). Harus 16 digit angka murni.";
            } elseif (!preg_match('/^[0-9]{16}$/', $rawNik)) {
                $status = 'Critical';
                $issues[] = "[CRITICAL] NIK '{$nikVal}' tidak valid. Harus persis 16 digit angka murni.";
            }
        }
        }

        // 2. EVALUASI NOMOR KARTU KELUARGA (KK)
        $kkVal = $cleanRow['nomor_kartu_keluarga'] ?? ($cleanRow['no_kk'] ?? ($cleanRow['kk'] ?? null));
        if ($kkVal !== null && $kkVal !== '') {
            $rawKk = trim((string)$kkVal);
            if (preg_match('/[\.,]/', $rawKk)) {
                $status = 'Critical';
                $issues[] = "[CRITICAL] Nomor KK '{$kkVal}' tidak valid. Mengandung tanda titik atau koma (format desimal / cacat data). Harus 16 digit angka murni.";
            } elseif (!preg_match('/^[0-9]{16}$/', $rawKk)) {
                $status = 'Critical';
                $issues[] = "[CRITICAL] Nomor KK '{$kkVal}' tidak valid. Harus persis 16 digit angka murni.";
            }
        }

        // 3. EVALUASI NAMA LENGKAP
        if (array_intersect(array_keys($cleanRow), ['nama', 'nama_lengkap'])) {
        $namaVal = $cleanRow['nama'] ?? ($cleanRow['nama_lengkap'] ?? null);
        if ($namaVal === null || $namaVal === '') {
            $status = 'Critical';
            $issues[] = '[CRITICAL] Nama lengkap kosong.';
        } else {
            $rawNama = trim((string)$namaVal);
            if (preg_match('/[0-9]/', $rawNama)) {
                $status = 'Critical';
                $issues[] = "[CRITICAL] Nama '{$namaVal}' tidak valid (mengandung angka/digit).";
            } elseif (!preg_match('/^[a-zA-Z\s\.\,\'\-]+$/u', $rawNama)) {
                $status = 'Critical';
                $issues[] = "[CRITICAL] Nama '{$namaVal}' tidak valid (mengandung karakter simbol khusus).";
            }
        }
        }

        }

        // 4. EVALUASI DESIL KESEJAHTERAAN
        $desilVal = $cleanRow['desil_nasional'] ?? ($cleanRow['desil'] ?? null);
        if ($desilVal !== null && $desilVal !== '') {
            $dInt = (int)$desilVal;
            if ($dInt < 1 || $dInt > 10) {
                $status = 'Critical';
                $issues[] = "[CRITICAL] Desil '{$desilVal}' di luar jangkauan valid (1 s.d. 10).";
            }
        }

        // 5. EVALUASI USIA / UMUR
        $usiaVal = $cleanRow['usia'] ?? ($cleanRow['umur'] ?? null);
        if ($usiaVal !== null && $usiaVal !== '') {
            if (!is_numeric($usiaVal) || (int)$usiaVal < 0 || (int)$usiaVal > 120) {
                $status = 'Critical';
                $issues[] = "[CRITICAL] Nilai Usia '{$usiaVal}' tidak valid (harus 0 s.d. 120 tahun).";
            }
        }

        // 6. EVALUASI KODE KATEGORIKAL BERDASARKAN KAMUS BAST TERLATIH
        foreach ($cleanRow as $col => $val) {
            if ($val === null || $val === '') {
                if (!empty($varDict[$col]['rules']['required'])) {
                    if ($status === 'Valid') $status = 'Warning';
                    $issues[] = "[WARNING] Variabel '{$varDict[$col]['label']}' wajib diisi.";
                }
                continue;
            }
            if (isset($varDict[$col])) {
                $metaVar = $varDict[$col];
                $rule = $metaVar['rules'] ?? [];
                $value = (string) $val;
                $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
                $invalid = null;
                if (isset($rule['max_length']) && $length > (int)$rule['max_length']) {
                    $invalid = 'melebihi panjang maksimum';
                } elseif (isset($rule['exact_length']) && $length !== (int)$rule['exact_length']) {
                    $invalid = 'panjang tidak sesuai';
                } elseif (isset($rule['range'][0], $rule['range'][1]) &&
                    (!is_numeric($value) || $value < $rule['range'][0] || $value > $rule['range'][1])) {
                    $invalid = 'di luar rentang';
                } elseif (!empty($rule['regex']) && @preg_match('/' . str_replace('/', '\/', $rule['regex']) . '/u', $value) === 0) {
                    $invalid = 'format tidak sesuai';
                } elseif (preg_match('/^(int|integer|bigint|smallint)\b/i', $rule['datatype'] ?? $metaVar['datatype'] ?? '') &&
                    !preg_match('/^-?[0-9]+$/', $value)) {
                    $invalid = 'bukan bilangan bulat';
                }
                if ($invalid !== null) {
                    if ($status === 'Valid') $status = 'Warning';
                    $issues[] = "[WARNING] Variabel '{$metaVar['label']}' {$invalid}.";
                }
                $allowedCodes = $rule['allowed_codes'] ?? [];
                
                if (!empty($allowedCodes)) {
                    $validCodes = array_column($allowedCodes, 'code');
                    $validLabels = array_map('strtolower', array_column($allowedCodes, 'label'));
                    $strVal = strtolower((string)$val);
                    
                    $matched = in_array((string)$val, array_map('strval', $validCodes), true)
                        || in_array($strVal, $validLabels, true);

                    if (!$matched) {
                        if ($status === 'Valid') $status = 'Warning';
                        $sampleCodes = implode(', ', array_slice(array_column($allowedCodes, 'label'), 0, 4));
                        $issues[] = "[WARNING] Nilai variabel '{$metaVar['label']}' ('{$val}') tidak sesuai pilihan kamus aktif ({$sampleCodes}).";
                    }
                }
            }
        }

        return [
            'status' => $status,
            'issues' => $issues,
            'is_valid' => ($status === 'Valid'),
            'is_critical' => ($status === 'Critical'),
            'is_warning' => ($status === 'Warning'),
            'total_tested' => count($cleanRow)
        ];
    }

    /**
     * Dapatkan path executable Python yang tersedia
     */
    private static function getPythonBinary(): ?string
    {
        $projectPy = base_path('python/python.exe');
        if (file_exists($projectPy)) return $projectPy;

        $bundled = base_path('php/python.exe');
        if (file_exists($bundled)) return $bundled;

        $rootPy = base_path('python.exe');
        if (file_exists($rootPy)) return $rootPy;

        // Cek PATH sistem
        $out = @shell_exec('python --version 2>&1');
        if ($out && str_contains(strtolower($out), 'python')) {
            return 'python';
        }

        return null;
    }
}
