<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

class OfficialMetadataCatalog
{
    private static ?array $cache = null;
    private static ?array $rulesCache = null;

    public static function clearCache(): void
    {
        self::$cache = null;
        self::$rulesCache = null;
    }

    private static function path(): string
    {
        return storage_path('app/bast_metadata/catalog.json');
    }

    public static function all(): array
    {
        if (self::$cache !== null) return self::$cache;
        $items = File::exists(self::path()) ? json_decode(File::get(self::path()), true) : [];
        if (!is_array($items)) $items = [];
        if (!$items && !File::exists(self::path())) {
            $dir = storage_path('app/bast_metadata');
            foreach ([
                'legacy_dtsen' => ['DTSEN BAST Aktif', 'DTSEN', '2026', 'active_rules.json'],
                'legacy_podes' => ['Kamus PODES Resmi', 'PODES', '2021', 'podes_2021_dictionary.json'],
            ] as $id => [$name, $category, $year, $file]) {
                if (File::exists($dir . DIRECTORY_SEPARATOR . $file)) {
                    $items[$id] = compact('id', 'name', 'category', 'year') + [
                        'source_file' => $file, 'active' => true, 'created_at' => date('c'),
                    ];
                }
            }
            if ($items) self::save($items);
        }
        return self::$cache = $items;
    }

    public static function save(array $items): void
    {
        File::ensureDirectoryExists(dirname(self::path()));
        File::put(self::path(), json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        self::$cache = $items;
        self::$rulesCache = null;
    }

    public static function archive(string $name, string $category, string $year, string $file, array $rules, ?string $storedFile = null): void
    {
        $items = self::all();
        $id = 'md_' . bin2hex(random_bytes(8));
        $dest = storage_path("app/bast_metadata/versions/{$id}.json");
        File::ensureDirectoryExists(dirname($dest));
        File::put($dest, json_encode($rules, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $items[$id] = compact('id', 'name', 'category', 'year') + [
            'source_file' => $file, 'stored_file' => $storedFile, 'active' => true, 'created_at' => date('c'),
        ];
        self::save($items);
    }

    public static function activate(array $ids): void
    {
        $items = self::all();
        foreach ($items as $id => &$item) $item['active'] = in_array($id, $ids, true);
        unset($item);
        self::save($items);
    }

    public static function update(string $id, string $name, string $category, string $year): void
    {
        $items = self::all();
        if (!isset($items[$id])) return;
        $items[$id] = array_merge($items[$id], compact('name', 'category', 'year'));
        self::save($items);
    }

    public static function activeRules(): array
    {
        if (self::$rulesCache !== null) return self::$rulesCache;
        $out = [];
        foreach (self::all() as $id => $item) {
            if (empty($item['active'])) continue;
            // Resolve paths relative to this installation, including older catalogs.
            $file = match ($id) {
                'legacy_dtsen' => storage_path('app/bast_metadata/active_rules.json'),
                'legacy_podes' => storage_path('app/bast_metadata/podes_2021_dictionary.json'),
                default => storage_path("app/bast_metadata/versions/{$id}.json"),
            };
            if (!File::exists($file)) {
                $oldPath = $item['rules_file'] ?? $item['dictionary_file'] ?? null;
                if (!$oldPath || !File::exists($oldPath)) continue;
                $file = $oldPath;
            }
            $rules = json_decode(File::get($file), true);
            if (!is_array($rules)) continue;
            if (isset($rules['datasets'])) {
                $out[] = $rules;
            } elseif (is_array($rules['variables'] ?? null)) {
                $variables = [];
                foreach ($rules['variables'] as $key => $variable) {
                    if (!is_array($variable)) continue;
                    $variables[] = array_merge($variable, ['key' => $variable['key'] ?? $variable['code'] ?? $key]);
                }
                $out[] = ['metadata_info' => ['title' => $item['name'], 'version' => $item['year']],
                    'datasets' => ['variabel_tambahan' => ['title' => $item['name'], 'variables' => $variables]]];
            }
        }
        return self::$rulesCache = $out;
    }

    public static function mergedActiveRules(): array
    {
        $groups = ['keluarga' => [], 'anggota_keluarga' => [], 'variabel_tambahan' => []];
        $index = [];
        $info = ['title' => 'Belum ada kamus aktif', 'version' => '—', 'source' => '—'];
        foreach (self::activeRules() as $rules) {
            $info = array_merge($info, $rules['metadata_info'] ?? []);
            foreach ($rules['datasets'] ?? [] as $group => $dataset) {
                $group = array_key_exists($group, $groups) ? $group : 'variabel_tambahan';
                foreach ($dataset['variables'] ?? [] as $variable) {
                    $key = strtolower(trim((string)($variable['key'] ?? $variable['code'] ?? '')));
                    if ($key === '') continue;
                    $variable['key'] = $key;
                    $groups[$group][$key] = $variable;
                    $index[$group . ':' . $key] = true;
                }
            }
        }
        $datasets = [];
        foreach ($groups as $group => $variables) {
            $datasets[$group] = ['title' => str_replace('_', ' ', $group), 'variables' => array_values($variables)];
        }
        return ['metadata_info' => $info, 'datasets' => $datasets, 'total_variables' => count($index),
            'total_keluarga_vars' => count($groups['keluarga']),
            'total_anggota_vars' => count($groups['anggota_keluarga']),
            'total_extra_vars' => count($groups['variabel_tambahan'])];
    }
}
