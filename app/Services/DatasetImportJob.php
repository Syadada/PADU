<?php

namespace App\Services;

use Illuminate\Support\Str;
use RuntimeException;

class DatasetImportJob
{
    private static function directory(): string
    {
        $dir = storage_path('app/import-jobs');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Folder status impor tidak dapat dibuat.');
        }
        return $dir;
    }

    public static function synchronized(callable $callback)
    {
        $lock = fopen(self::directory() . '/control.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Kunci kontrol impor tidak tersedia.');
        }
        try {
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function path(string $id, string $suffix): string
    {
        if (!Str::isUuid($id)) {
            throw new RuntimeException('ID impor tidak valid.');
        }
        return self::directory() . '/' . $id . $suffix;
    }

    public static function status(string $id): ?array
    {
        $path = self::path($id, '.json');
        return is_file($path) ? json_decode(file_get_contents($path), true) : null;
    }

    public static function save(string $id, array $data): void
    {
        $path = self::path($id, '.json');
        $temp = $path . '.tmp';
        if (file_put_contents($temp, json_encode($data, JSON_THROW_ON_ERROR)) === false || !rename($temp, $path)) {
            throw new RuntimeException('Status impor tidak dapat disimpan.');
        }
    }

    public static function active(): ?string
    {
        $path = self::directory() . '/active';
        return is_file($path) ? trim(file_get_contents($path)) : null;
    }

    public static function cancelled(string $id): bool
    {
        return is_file(self::path($id, '.cancel'));
    }

    public static function requestCancel(string $id): void
    {
        if (file_put_contents(self::path($id, '.cancel'), '1') === false) {
            throw new RuntimeException('Permintaan pembatalan gagal disimpan.');
        }
    }

    private static function recoverQueued(): void
    {
        $id = self::active();
        if (!$id) return;
        $job = self::status($id);
        if ($job && ($job['status'] ?? '') === 'queued' && time() - ($job['created_at'] ?? time()) > 60) {
            self::save($id, array_merge($job, ['status' => 'failed', 'message' => 'Proses latar belakang gagal dimulai. Silakan coba lagi.']));
            @unlink(self::directory() . '/active');
        }
    }

    public static function statusForClient(string $id): ?array
    {
        return self::synchronized(function () use ($id) {
            self::recoverQueued();
            return self::status($id);
        });
    }

    public static function claim(string $id): ?array
    {
        return self::synchronized(function () use ($id) {
            $job = self::status($id);
            if (!$job || self::active() !== $id || ($job['status'] ?? '') !== 'queued') return null;
            self::save($id, array_merge($job, ['status' => 'running']));
            return $job;
        });
    }

    public static function enqueue(string $file): string
    {
        return self::synchronized(function () use ($file) {
            self::recoverQueued();
            if (self::active()) {
                throw new RuntimeException('Impor lain masih berjalan. Tunggu atau batalkan terlebih dahulu.');
            }
            $id = (string) Str::uuid();
            self::save($id, ['status' => 'queued', 'file' => $file, 'created_at' => time()]);
            if (file_put_contents(self::directory() . '/active', $id) === false) {
                throw new RuntimeException('Status impor aktif tidak dapat disimpan.');
            }
            try {
                $command = [PHP_BINARY, base_path('scratch/dataset_import_worker.php'), $id];
                $log = self::path($id, '.log');
                $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
                if (PHP_OS_FAMILY === 'Windows') {
                    $quote = fn ($value) => "'" . str_replace("'", "''", $value) . "'";
                    $script = self::path($id, '.ps1');
                    $arguments = $quote('"' . $command[1] . '"') . ', ' . $quote($id);
                    $content = '$ErrorActionPreference = "Stop"' . PHP_EOL .
                        'Start-Process -FilePath ' . $quote(PHP_BINARY) . ' -ArgumentList @(' . $arguments . ')' .
                        ' -WindowStyle Hidden -RedirectStandardOutput ' . $quote($log) .
                        ' -RedirectStandardError ' . $quote(self::path($id, '.error.log')) . PHP_EOL;
                    if (file_put_contents($script, $content) === false) {
                        throw new RuntimeException('Skrip peluncur impor tidak dapat dibuat.');
                    }
                    $powershell = (getenv('SystemRoot') ?: 'C:/Windows') . '/System32/WindowsPowerShell/v1.0/powershell.exe';
                    $launch = [$powershell, '-NoProfile', '-NonInteractive', '-WindowStyle', 'Hidden',
                        '-ExecutionPolicy', 'Bypass', '-File', $script];
                } else {
                    $launch = 'nohup ' . implode(' ', array_map('escapeshellarg', $command)) .
                        ' > ' . escapeshellarg($log) . ' 2>&1 < /dev/null &';
                }
                // Redirect handles to files so the web request never waits for worker pipes.
                // PowerShell opens the worker logs separately. Keep launcher handles distinct on Windows.
                $launcherLog = PHP_OS_FAMILY === 'Windows' ? self::path($id, '.launcher.log') : $log;
                $process = proc_open($launch, [
                    0 => ['file', $null, 'r'],
                    1 => ['file', $launcherLog, 'a'],
                    2 => ['file', $launcherLog, 'a'],
                ], $pipes, base_path(), null, ['bypass_shell' => PHP_OS_FAMILY === 'Windows']);
                if (!is_resource($process) || proc_close($process) !== 0) {
                    throw new RuntimeException('Proses impor tidak dapat dijalankan.');
                }
            } catch (\Throwable $e) {
                @unlink(self::directory() . '/active');
                self::save($id, ['status' => 'failed', 'message' => $e->getMessage()]);
                throw $e;
            }
            return $id;
        });
    }

    public static function finish(string $id, array $result): void
    {
        self::synchronized(function () use ($id, $result) {
            self::save($id, $result);
            if (self::active() === $id) {
                @unlink(self::directory() . '/active');
            }
            @unlink(self::path($id, '.cancel'));
        });
    }
}
