<?php

namespace Tests\Feature;

use App\Http\Controllers\DtsenController;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DatasetChunkUploadTest extends TestCase
{
    private int $ownerId;
    private int $otherId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ownerId = random_int(1000000000, 1500000000);
        $this->otherId = $this->ownerId + 1;
    }

    private function asUser(int $id): self
    {
        $user = (new User())->forceFill(['id' => $id, 'name' => 'Test', 'role' => 'superadmin', 'first_login' => false]);
        $this->actingAs($user);
        return $this;
    }

    protected function tearDown(): void
    {
        foreach ([$this->ownerId, $this->otherId] as $id) {
            File::deleteDirectory(storage_path('app/dataset_uploads/' . $id));
        }
        parent::tearDown();
    }

    public function test_chunks_are_ordered_retryable_and_owned_by_the_uploader(): void
    {
        $id = $this->asUser($this->ownerId)->postJson('/dtsen/uploads', [
            'name' => 'test.csv', 'size' => 6, 'source' => 'data',
        ])->assertOk()->json('id');

        $url = '/dtsen/uploads/' . $id;
        $chunk = fn (string $content) => UploadedFile::fake()->createWithContent('chunk.bin', $content);
        $this->postJson($url . '/complete')->assertStatus(409);
        $this->post($url . '/chunk', ['offset' => 0, 'chunk' => $chunk('abc')])->assertOk()->assertJsonPath('next_offset', 3);
        $this->post($url . '/chunk', ['offset' => 0, 'chunk' => $chunk('abc')])->assertOk()->assertJsonPath('next_offset', 3);
        $this->post($url . '/chunk', ['offset' => 0, 'chunk' => $chunk('xyz')], ['Accept' => 'application/json'])->assertStatus(409);
        $this->post($url . '/chunk', ['offset' => 4, 'chunk' => $chunk('de')], ['Accept' => 'application/json'])->assertStatus(409);
        $this->asUser($this->otherId)->postJson($url . '/complete')->assertNotFound();
        $this->asUser($this->ownerId)->post($url . '/chunk', ['offset' => 3, 'chunk' => $chunk('def')])
            ->assertOk()->assertJsonPath('next_offset', 6);

        $this->mock(DtsenController::class)->shouldReceive('uploadDatasetFile')->once()
            ->andReturn(redirect('/dtsen/data'));
        $this->postJson($url . '/complete')->assertOk()->assertJsonStructure(['redirect']);
        $this->postJson($url . '/complete')->assertOk()->assertJsonStructure(['redirect']);
    }

    public function test_rejects_unsupported_names(): void
    {
        $this->asUser($this->ownerId)->postJson('/dtsen/uploads', [
            'name' => '../test.php', 'size' => 10,
        ])->assertStatus(422);
    }
}
