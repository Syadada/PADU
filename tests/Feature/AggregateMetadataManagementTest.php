<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class AggregateMetadataManagementTest extends TestCase
{
    private string $originalStoragePath;
    private string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStoragePath = app()->storagePath();
        $this->testStoragePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'padu-metadata-test-' . Str::uuid();
        app()->useStoragePath($this->testStoragePath);
        $this->actingAs((new User())->forceFill([
            'id' => random_int(1000000000, 1500000000),
            'name' => 'Metadata Test',
            'role' => 'superadmin',
            'first_login' => false,
        ]));
    }

    protected function tearDown(): void
    {
        app()->useStoragePath($this->originalStoragePath);
        File::deleteDirectory($this->testStoragePath);
        parent::tearDown();
    }

    public function test_metadata_version_can_be_updated_and_deleted_without_changing_other_versions(): void
    {
        $targetId = (string) Str::uuid();
        $otherId = (string) Str::uuid();
        $catalogPath = storage_path('app/aggregate-data/susenas/metadata_catalog.json');
        File::ensureDirectoryExists(dirname($catalogPath));
        File::put($catalogPath, json_encode(['versions' => [
            ['id' => $targetId, 'name' => 'Metadata lama', 'year' => '2021', 'rules' => ['keep' => 'original']],
            ['id' => $otherId, 'name' => 'Metadata lain', 'year' => '2022', 'rules' => ['keep' => 'other']],
        ]], JSON_THROW_ON_ERROR));

        $this->put('/pengolahan/susenas/metadata/' . $targetId, [
            'name' => 'Metadata diperbarui',
            'year' => '2024',
        ])->assertRedirect('/pengolahan/susenas');

        $versions = json_decode(File::get($catalogPath), true)['versions'];
        $this->assertSame('Metadata diperbarui', $versions[0]['name']);
        $this->assertSame('2024', $versions[0]['year']);
        $this->assertSame(['keep' => 'original'], $versions[0]['rules']);
        $this->assertSame($otherId, $versions[1]['id']);

        $this->delete('/pengolahan/susenas/metadata/' . $targetId)->assertRedirect('/pengolahan/susenas');
        $versions = json_decode(File::get($catalogPath), true)['versions'];
        $this->assertCount(1, $versions);
        $this->assertSame($otherId, $versions[0]['id']);
    }
}
