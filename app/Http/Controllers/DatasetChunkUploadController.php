<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

class DatasetChunkUploadController extends Controller
{
    private const EXTENSIONS = ['csv', 'xlsx', 'xls', 'dbf', 'zip', 'parquet', 'pq', 'json', 'jsonl', 'ndjson', 'tsv', 'txt', 'dat', 'ods'];

    private function directory(Request $request): string
    {
        $dir = storage_path('app/dataset_uploads/' . $request->user()->getAuthIdentifier());
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Folder unggahan sementara tidak dapat dibuat.');
        }
        return $dir;
    }

    private function paths(Request $request, string $id): array
    {
        abort_unless(Str::isUuid($id), 404);
        $base = $this->directory($request) . DIRECTORY_SEPARATOR . $id;
        return [$base . '.json', $base . '.part', $base . '.lock'];
    }

    private function pruneExpired(Request $request): void
    {
        foreach (glob($this->directory($request) . DIRECTORY_SEPARATOR . '*.json') ?: [] as $manifest) {
            if (filemtime($manifest) > time() - 86400) continue;
            $base = substr($manifest, 0, -5);
            $lock = fopen($base . '.lock', 'c');
            if (!$lock) continue;
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                clearstatcache(true, $manifest);
                if (is_file($manifest) && filemtime($manifest) <= time() - 86400) {
                    if (is_file($base . '.part')) unlink($base . '.part');
                    unlink($manifest);
                }
                flock($lock, LOCK_UN);
            }
            fclose($lock);
        }
    }

    private function locked(Request $request, string $id, callable $callback)
    {
        [$manifest, $part, $lockPath] = $this->paths($request, $id);
        abort_unless(is_file($manifest), 404);
        $lock = fopen($lockPath, 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Unggahan sedang digunakan.');
        }
        try {
            $info = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
            return $callback($info, $manifest, $part);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function init(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:240'],
            'size' => ['required', 'integer', 'min:1'],
            'source' => ['nullable', 'in:data,files'],
        ]);
        $name = $data['name'];
        abort_if(str_contains($name, '/') || str_contains($name, chr(92)) ||
            !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS, true), 422, 'Format berkas tidak didukung.');
        $this->pruneExpired($request);
        $id = (string) Str::uuid();
        [$manifest, $part] = $this->paths($request, $id);
        $limits = array_filter([
            ini_parse_quantity(ini_get('upload_max_filesize')),
            ini_parse_quantity(ini_get('post_max_size')),
        ], fn ($value) => $value > 0);
        $limit = $limits ? min($limits) : 0;
        $chunkSize = min(8 * 1024 * 1024, $limit > 0 ? max(1, intdiv($limit, 2)) : 8 * 1024 * 1024);
        $info = ['name' => $name, 'size' => (int) $data['size'], 'source' => $data['source'] ?? 'files', 'status' => 'uploading'];
        if (file_put_contents($manifest, json_encode($info, JSON_THROW_ON_ERROR), LOCK_EX) === false || file_put_contents($part, '') === false) {
            throw new RuntimeException('Berkas sementara tidak dapat dibuat.');
        }
        return response()->json(['id' => $id, 'chunk_size' => $chunkSize]);
    }

    public function chunk(Request $request, string $id)
    {
        $data = $request->validate(['offset' => ['required', 'integer', 'min:0'], 'chunk' => ['required', 'file']]);
        $file = $request->file('chunk');
        $length = $file->getSize();
        abort_if($length < 1 || $length > 8 * 1024 * 1024, 422, 'Ukuran bagian tidak valid.');
        return $this->locked($request, $id, function ($info, $manifest, $part) use ($data, $file, $length) {
            abort_unless($info['status'] === 'uploading', 409, 'Unggahan sudah ditutup.');
            clearstatcache(true, $part);
            $current = filesize($part);
            $offset = (int) $data['offset'];
            abort_if($offset > $current || $offset + $length > $info['size'], 409, 'Posisi bagian tidak valid.');
            $input = fopen($file->getRealPath(), 'rb');
            $output = fopen($part, 'c+b');
            if (!$input || !$output) {
                if ($input) fclose($input);
                if ($output) fclose($output);
                throw new RuntimeException('Berkas bagian tidak dapat dibuka.');
            }
            try {
                if ($offset < $current) {
                    abort_if($offset + $length > $current, 409, 'Bagian tumpang tindih.');
                    fseek($output, $offset);
                    $existing = fread($output, $length);
                    $incoming = stream_get_contents($input);
                    abort_unless(hash_equals(hash('sha256', $existing), hash('sha256', $incoming)), 409, 'Isi bagian berbeda.');
                } else {
                    fseek($output, $offset);
                    $written = stream_copy_to_stream($input, $output);
                    if ($written !== $length) {
                        ftruncate($output, $offset);
                        throw new RuntimeException('Bagian gagal ditulis lengkap.');
                    }
                    fflush($output);
                    $current += $written;
                }
            } finally {
                fclose($input);
                fclose($output);
            }
            touch($manifest);
            return response()->json(['next_offset' => $current]);
        });
    }

    public function complete(Request $request, string $id)
    {
        set_time_limit(0);
        return $this->locked($request, $id, function ($info, $manifest, $part) use ($request) {
            if ($info['status'] === 'complete') {
                return response()->json($info['result']);
            }
            abort_unless($info['status'] === 'uploading', 409, 'Pemrosesan sudah dimulai. Periksa folder dataset.');
            clearstatcache(true, $part);
            abort_unless(is_file($part) && filesize($part) === $info['size'], 409, 'Berkas belum lengkap.');
            $info['status'] = 'processing';
            file_put_contents($manifest, json_encode($info, JSON_THROW_ON_ERROR), LOCK_EX);
            $request->files->set('dataset_file', new UploadedFile($part, $info['name'], null, UPLOAD_ERR_OK, true));
            $request->merge(['source' => $info['source']]);
            $response = app(DtsenController::class)->uploadDatasetFile($request);
            $error = $request->session()->get('error');
            if ($error) {
                $info['status'] = 'failed';
                file_put_contents($manifest, json_encode($info, JSON_THROW_ON_ERROR), LOCK_EX);
                return response()->json(['message' => $error], 422);
            }
            $result = [
                'redirect' => $response->getTargetUrl(),
                'message' => $request->session()->get('warning') ?? $request->session()->get('success') ?? 'Berkas disimpan.',
            ];
            $info['status'] = 'complete';
            $info['result'] = $result;
            file_put_contents($manifest, json_encode($info, JSON_THROW_ON_ERROR), LOCK_EX);
            return response()->json($result);
        });
    }
}
