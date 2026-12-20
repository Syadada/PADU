<?php

namespace Tests\Feature;

use App\Services\BastMetadataQualityService;
use App\Services\MetadataTranslatorService;
use App\Services\OfficialMetadataCatalog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class MetadataCatalogTest extends TestCase
{
    public function test_uploaded_codebooks_are_independent_and_used_when_active(): void
    {
        $originalStorage = $this->app->storagePath();
        $temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'padu-metadata-test-' . bin2hex(random_bytes(8));
        File::ensureDirectoryExists($temp);
        $this->app->useStoragePath($temp);
        OfficialMetadataCatalog::clearCache();
        MetadataTranslatorService::clearCache();
        try {
            $first = $temp . DIRECTORY_SEPARATOR . 'first.json';
            File::put($first, json_encode(['variables' => [
                ['key' => 'r107a', 'label' => 'Ada Wilayah Desa', 'rules' => [
                    'allowed_codes' => [['code' => '1', 'label' => 'Ya'], ['code' => '2', 'label' => 'Tidak']],
                ]],
            ]]));
            $result = BastMetadataQualityService::trainFromUploadedExcel(new UploadedFile($first, 'podes.json', null, null, true), 'PODES 2020');
            $this->assertTrue($result['success'], $result['message'] ?? '');
            OfficialMetadataCatalog::archive('PODES', 'PODES', '2020', 'podes.json', $result['rules'], $result['archived_file']);
            $firstId = array_key_first(OfficialMetadataCatalog::all());

            $second = $temp . DIRECTORY_SEPARATOR . 'second.csv';
            File::put($second, "kode,label,datatype\nr502c,Status Desa,integer\n");
            $result = BastMetadataQualityService::trainFromUploadedExcel(new UploadedFile($second, 'dtsen.csv', null, null, true), 'DTSEN 2021');
            $this->assertTrue($result['success'], $result['message'] ?? '');
            OfficialMetadataCatalog::archive('DTSEN', 'DTSEN', '2021', 'dtsen.csv', $result['rules'], $result['archived_file']);
            MetadataTranslatorService::clearCache();

            $this->assertCount(2, OfficialMetadataCatalog::all());
            $this->assertSame('Ada Wilayah Desa (R107A)', MetadataTranslatorService::getVariableLabel('r107a'));
            $this->assertSame('Ya', MetadataTranslatorService::translate('r107a', '1'));
            $this->assertTrue(BastMetadataQualityService::evaluateRow(['r107a' => '9'])['is_warning']);
            OfficialMetadataCatalog::archive('Kamus lama', 'PODES', '2021', 'lama.json', [
                'datasets' => ['variabel_tambahan' => ['variables' => [
                    ['key' => 'r999a', 'label' => 'Variabel lama tanpa tipe'],
                ]]],
            ]);
            config(['session.driver' => 'array', 'cache.default' => 'array']);
            $user = new User(['name' => 'Admin', 'email' => 'admin@example.test', 'role' => 'superadmin']);
            $user->id = 1;
            $this->actingAs($user)->withoutMiddleware()->get(route('admin.metadata'))
                ->assertOk()->assertSee('Ada Wilayah')->assertSee('Periksa QC Metadata Aktif')
                ->assertSee('Variabel lama tanpa tipe')->assertSee('Belum ditentukan');
            OfficialMetadataCatalog::activate([$firstId]);
            MetadataTranslatorService::clearCache();
            $this->assertArrayNotHasKey('r502c', MetadataTranslatorService::getActiveVariableLabels());
            $this->assertSame('Ya', MetadataTranslatorService::translate('r107a', '1'));
        } finally {
            $this->app->useStoragePath($originalStorage);
            OfficialMetadataCatalog::clearCache();
            MetadataTranslatorService::clearCache();
            File::deleteDirectory($temp);
        }
    }
}
