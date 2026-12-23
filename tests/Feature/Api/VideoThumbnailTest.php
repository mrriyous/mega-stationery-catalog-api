<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Video;
use App\Services\VideoThumbnailService;
use App\Support\Ffmpeg;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VideoThumbnailTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_service_creates_a_small_jpeg_from_a_stored_cover(): void
    {
        if (! is_executable(Ffmpeg::binary())) {
            $this->markTestSkipped('FFmpeg is not installed.');
        }
        Storage::fake('s3');
        Storage::disk('s3')->put('covers/big.png', UploadedFile::fake()->image('big.png', 1080, 1920)->getContent());

        $thumbnailPath = app(VideoThumbnailService::class)->generate('covers/big.png');

        $this->assertStringStartsWith('thumbnails/', $thumbnailPath);
        [$width, , $type] = getimagesizefromstring(Storage::disk('s3')->get($thumbnailPath));
        $this->assertSame(VideoThumbnailService::WIDTH, $width);
        $this->assertSame(IMAGETYPE_JPEG, $type);
    }

    public function test_uploaded_cover_gets_a_thumbnail_that_the_cover_url_serves(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('thumbnails/small.jpg', 'thumbnail');
        $this->mock(VideoThumbnailService::class)
            ->shouldReceive('generate')->once()->withArgs(fn (string $path) => str_starts_with($path, 'covers/'))
            ->andReturn('thumbnails/small.jpg');
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $video = Video::factory()->make();

        $id = $this->post('/api/videos', [
            'category_id' => $video->category_id,
            'product_code' => 'THUMB-1',
            'product_name' => 'Thumbnail',
            'normal_price' => '10.000',
            'wholesale_price' => '8.000',
            'video' => UploadedFile::fake()->create('product.mp4', 10, 'video/mp4'),
            'cover' => UploadedFile::fake()->image('cover.png'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.cover_extension', 'jpg')
            ->json('data.id');

        $this->assertSame('thumbnails/small.jpg', Video::findOrFail($id)->thumbnail_path);
        $this->assertStringContainsString('thumbnails/small.jpg', $this->get("/api/videos/{$id}/cover")->assertRedirect()->headers->get('Location'));
    }

    public function test_cover_url_falls_back_to_full_cover_when_thumbnail_is_missing(): void
    {
        Storage::fake('s3');
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $video = Video::factory()->create(['cover_path' => 'covers/full.jpg', 'thumbnail_path' => 'thumbnails/gone.jpg']);
        Storage::disk('s3')->put('covers/full.jpg', 'cover');

        $location = $this->get("/api/videos/{$video->id}/cover")->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('covers/full.jpg', $location);
    }

    public function test_replacing_or_removing_cover_replaces_or_clears_thumbnail(): void
    {
        Storage::fake('s3');
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $video = Video::factory()->create(['cover_path' => 'covers/old.jpg', 'thumbnail_path' => 'thumbnails/old.jpg']);
        Storage::disk('s3')->put('covers/old.jpg', 'cover');
        Storage::disk('s3')->put('thumbnails/old.jpg', 'thumbnail');
        $this->mock(VideoThumbnailService::class)
            ->shouldReceive('generate')->once()->andReturn('thumbnails/new.jpg');
        $fields = $video->only(['category_id', 'product_code', 'product_name', 'normal_price', 'wholesale_price']);

        $this->post("/api/videos/{$video->id}", [...$fields, '_method' => 'PUT', 'cover' => UploadedFile::fake()->image('new.jpg')], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertSame('thumbnails/new.jpg', $video->fresh()->thumbnail_path);
        Storage::disk('s3')->assertMissing(['covers/old.jpg', 'thumbnails/old.jpg']);

        $this->putJson("/api/videos/{$video->id}", [...$fields, 'remove_cover' => true])->assertOk();

        $this->assertNull($video->fresh()->thumbnail_path);
    }

    public function test_backfill_generates_missing_thumbnails_and_publishes_sync_change(): void
    {
        Storage::fake('s3');
        $missing = Video::factory()->create(['cover_path' => 'covers/a.png', 'thumbnail_path' => null]);
        $done = Video::factory()->create(['cover_path' => 'covers/b.jpg', 'thumbnail_path' => 'thumbnails/b.jpg']);
        $noCover = Video::factory()->create(['cover_path' => null, 'thumbnail_path' => null]);
        $updatedAt = $missing->updated_at->toISOString();
        $this->mock(VideoThumbnailService::class)
            ->shouldReceive('generate')->once()->with('covers/a.png')->andReturn('thumbnails/a.jpg');

        $this->artisan('video-thumbnails:generate')->assertSuccessful();

        $this->assertSame('thumbnails/a.jpg', $missing->fresh()->thumbnail_path);
        $this->assertSame($updatedAt, $missing->fresh()->updated_at->toISOString());
        $this->assertSame('thumbnails/b.jpg', $done->fresh()->thumbnail_path);
        $this->assertNull($noCover->fresh()->thumbnail_path);
        $this->assertDatabaseHas('sync_changes', ['entity_type' => 'video', 'entity_id' => $missing->id, 'action' => 'upsert']);
    }

    public function test_backfill_only_processes_given_video_ids(): void
    {
        Storage::fake('s3');
        $selected = Video::factory()->create(['cover_path' => 'covers/a.jpg', 'thumbnail_path' => null]);
        $other = Video::factory()->create(['cover_path' => 'covers/b.jpg', 'thumbnail_path' => null]);
        $this->mock(VideoThumbnailService::class)
            ->shouldReceive('generate')->once()->with('covers/a.jpg')->andReturn('thumbnails/a.jpg');

        $this->artisan('video-thumbnails:generate', ['ids' => [$selected->id]])->assertSuccessful();

        $this->assertSame('thumbnails/a.jpg', $selected->fresh()->thumbnail_path);
        $this->assertNull($other->fresh()->thumbnail_path);
    }

    public function test_resync_publishes_cover_changes_without_touching_video_version(): void
    {
        $withThumbnail = Video::factory()->create(['cover_path' => 'covers/a.jpg', 'thumbnail_path' => 'thumbnails/a.jpg']);
        $withoutThumbnail = Video::factory()->create(['cover_path' => 'covers/b.jpg', 'thumbnail_path' => null]);
        $updatedAt = $withThumbnail->updated_at->toISOString();

        $this->artisan('video-covers:resync')
            ->expectsOutput('Published 1 cover update(s).')
            ->assertSuccessful();

        $this->assertDatabaseHas('sync_changes', ['entity_type' => 'video', 'entity_id' => $withThumbnail->id, 'action' => 'upsert']);
        $this->assertDatabaseMissing('sync_changes', ['entity_type' => 'video', 'entity_id' => $withoutThumbnail->id]);
        $this->assertSame($updatedAt, $withThumbnail->fresh()->updated_at->toISOString());
    }
}
