<?php
namespace App\Services;

use Illuminate\Support\Facades\File;

class OfficialMetadataCatalog
{
    private static ?array $cache = null;
    private static ?array $rulesCache = null;
    private static function path(): string { return storage_path('app/bast_metadata/catalog.json'); }
    public static function all(): array
    {
        if(self::$cache!==null)return self::$cache;
        $d=File::exists(self::path())?json_decode(File::get(self::path()),true):[];
        if(!is_array($d)) $d=[];
        if(!$d) {
            $dir=storage_path('app/bast_metadata');
            $rules=$dir.'/active_rules.json'; $podes=$dir.'/podes_2021_dictionary.json';
            if(File::exists($rules)) $d['legacy_dtsen']=['id'=>'legacy_dtsen','name'=>'DTSEN BAST Aktif','category'=>'DTSEN','year'=>'2026','source_file'=>'active_rules.json','rules_file'=>$rules,'active'=>true,'created_at'=>date('c')];
            if(File::exists($podes)) $d['legacy_podes']=['id'=>'legacy_podes','name'=>'Kamus PODES Resmi','category'=>'PODES','year'=>'2021','source_file'=>'podes_2021_dictionary.json','dictionary_file'=>$podes,'active'=>true,'created_at'=>date('c')];
            if($d) self::save($d);
        }
        return self::$cache=$d;
    }
    public static function save(array $d): void { File::ensureDirectoryExists(dirname(self::path())); File::put(self::path(),json_encode($d,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)); self::$cache=$d; self::$rulesCache=null; }
    public static function archive(string $name,string $category,string $year,string $file): void
    {
        $rulesPath=storage_path('app/bast_metadata/active_rules.json'); $rules=json_decode(File::get($rulesPath),true) ?: [];
        $items=self::all(); $id='md_'.bin2hex(random_bytes(5)); $dest=storage_path("app/bast_metadata/versions/{$id}.json"); File::ensureDirectoryExists(dirname($dest)); File::put($dest,json_encode($rules,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        $items[$id]=['id'=>$id,'name'=>$name,'category'=>$category,'year'=>$year,'source_file'=>$file,'rules_file'=>$dest,'active'=>true,'created_at'=>date('c')]; self::save($items);
    }
    public static function activate(array $ids): void { $all=self::all(); foreach($all as $id=>&$item) $item['active']=in_array($id,$ids,true); self::save($all); }
    public static function update(string $id,string $name,string $category,string $year): void { $all=self::all(); if(isset($all[$id])) { $all[$id]['name']=$name;$all[$id]['category']=$category;$all[$id]['year']=$year;self::save($all); } }
    public static function activeRules(): array
    {
        if (self::$rulesCache !== null) return self::$rulesCache;
        $out=[];
        foreach(self::all() as $item) if(!empty($item['active'])) {
            $file=$item['rules_file']??$item['dictionary_file']??null;
            if($file && File::exists($file)) {
                $rules=json_decode(File::get($file),true);
                if(is_array($rules) && isset($rules['datasets'])) $out[]=$rules;
                elseif(is_array($rules['variables']??null)) $out[]=['datasets'=>['podes'=>['variables'=>array_map(fn($v)=>array_merge($v,['key'=>$v['key']??$v['code']??'']),$rules['variables'])]]];
            }
        }
        return self::$rulesCache=$out;
    }
}
