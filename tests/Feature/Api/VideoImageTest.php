<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoImage;
use App\Services\VideoCoverService;
use App\Services\VideoThumbnailService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VideoImageTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->mock(VideoThumbnailService::class)
            ->shouldReceive('fromFile')
            ->andReturnUsing(fn (string $file, int $width, string $folder) => "{$folder}/".Str::uuid().'.jpg');
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_upload_stores_ordered_images_with_chosen_cover_and_skips_frame_cover(): void
    {
        $this->mock(VideoCoverService::class)->shouldNotReceive('generate');

        $response = $this->post('/api/videos', [
            ...$this->fields(),
            'video' => UploadedFile::fake()->create('product.mp4', 10, 'video/mp4'),
            'images' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')],
            'cover_image' => 'new:1',
        ], ['Accept' => 'application/json'])->assertCreated();

        $video = Video::findOrFail($response->json('data.id'));
        [$first, $second] = $video->images->all();
        $this->assertSame($second->id, $video->cover_image_id);
        $this->assertNull($video->cover_path);
        $response->assertJsonCount(2, 'data.images')
            ->assertJsonPath('data.images.0.id', $first->id)
            ->assertJsonPath('data.images.0.version', pathinfo($first->display_path, PATHINFO_FILENAME))
            ->assertJsonPath('data.images.0.url', route('videos.images.show', [$video, $first], false))
            ->assertJsonPath('data.cover_image_id', $second->id)
            ->assertJsonPath('data.cover_version', pathinfo($second->thumbnail_path, PATHINFO_FILENAME))
            ->assertJsonPath('data.cover_url', route('videos.cover', $video, false));
        Storage::disk('s3')->assertExists([$first->path, $second->path]);
    }

    public function test_update_reorders_adds_removes_images_and_changes_cover(): void
    {
        $video = Video::factory()->create();
        $keep = VideoImage::factory()->for($video)->create(['sort_order' => 0]);
        $drop = VideoImage::factory()->for($video)->create(['sort_order' => 1]);
        $video->update(['cover_image_id' => $drop->id]);
        Storage::disk('s3')->put($drop->path, 'image');
        Storage::disk('s3')->put($drop->thumbnail_path, 'image');

        $this->post("/api/videos/{$video->id}", [
            ...$this->fields($video),
            '_method' => 'PUT',
            'images' => [UploadedFile::fake()->image('new.jpg')],
            'image_order' => ['new:0', "existing:{$keep->id}"],
            'cover_image' => "existing:{$keep->id}",
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonCount(2, 'data.images')
            ->assertJsonPath('data.images.1.id', $keep->id)
            ->assertJsonPath('data.cover_image_id', $keep->id);

        $this->assertModelMissing($drop);
        $this->assertSame(1, $keep->fresh()->sort_order);
        Storage::disk('s3')->assertMissing([$drop->path, $drop->thumbnail_path]);
    }

    public function test_removing_the_cover_image_falls_back_to_the_first_image(): void
    {
        $video = Video::factory()->create();
        $first = VideoImage::factory()->for($video)->create(['sort_order' => 0]);
        $cover = VideoImage::factory()->for($video)->create(['sort_order' => 1]);
        $video->update(['cover_image_id' => $cover->id]);

        $this->putJson("/api/videos/{$video->id}", [...$this->fields($video), 'image_order' => ["existing:{$first->id}"]])
            ->assertOk()
            ->assertJsonPath('data.cover_image_id', $first->id);

        $this->assertNull($video->fresh()->cover_image_id);
    }

    public function test_empty_image_order_removes_all_images_and_generates_frame_cover(): void
    {
        $video = Video::factory()->create();
        VideoImage::factory()->for($video)->create();
        $this->mock(VideoCoverService::class)
            ->shouldReceive('generate')->once()->with($video->video_path)->andReturn('covers/frame.jpg');

        $this->post("/api/videos/{$video->id}", [...$this->fields($video), '_method' => 'PUT', 'image_order' => ''], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonCount(0, 'data.images')
            ->assertJsonPath('data.cover_image_id', null);

        $this->assertSame('covers/frame.jpg', $video->fresh()->cover_path);
    }

    public function test_editing_without_image_fields_keeps_images_and_skips_frame_cover(): void
    {
        $video = Video::factory()->create();
        $image = VideoImage::factory()->for($video)->create();
        $this->mock(VideoCoverService::class)->shouldNotReceive('generate');

        $this->putJson("/api/videos/{$video->id}", [...$this->fields($video), 'product_name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.images.0.id', $image->id);
    }

    public function test_invalid_image_requests_are_rejected(): void
    {
        $video = Video::factory()->create();
        $foreign = VideoImage::factory()->create();
        $own = VideoImage::factory()->for($video)->create();

        $this->putJson("/api/videos/{$video->id}", [...$this->fields($video), 'image_order' => ["existing:{$foreign->id}"]])
            ->assertJsonValidationErrors('image_order');
        $this->putJson("/api/videos/{$video->id}", [...$this->fields($video), 'image_order' => ["existing:{$own->id}"], 'cover_image' => 'new:0'])
            ->assertJsonValidationErrors('cover_image');
        $this->post("/api/videos/{$video->id}", [
            ...$this->fields($video),
            '_method' => 'PUT',
            'images' => array_map(fn () => UploadedFile::fake()->image('x.jpg'), range(1, 10)),
        ], ['Accept' => 'application/json'])->assertJsonValidationErrors('images');
        $this->assertSame([$own->id], $video->images()->pluck('id')->all());
    }

    public function test_media_endpoints_serve_cover_image_thumbnail_and_scoped_display_image(): void
    {
        $video = Video::factory()->create(['cover_path' => 'covers/frame.jpg']);
        $image = VideoImage::factory()->for($video)->create();
        $foreign = VideoImage::factory()->create();
        Storage::disk('s3')->put($image->thumbnail_path, 'thumbnail');
        Storage::disk('s3')->put($image->display_path, 'display');

        $this->assertStringContainsString($image->thumbnail_path, $this->get("/api/videos/{$video->id}/cover")->assertRedirect()->headers->get('Location'));
        $this->assertStringContainsString($image->display_path, $this->get("/api/videos/{$video->id}/images/{$image->id}")->assertRedirect()->headers->get('Location'));
        $this->get("/api/videos/{$video->id}/images/{$foreign->id}")->assertNotFound();
    }

    public function test_import_turns_uploaded_covers_into_cover_images_and_skips_generated_ones(): void
    {
        $uploaded = Video::factory()->create(['cover_path' => 'covers/'.Str::random(40).'.png', 'thumbnail_path' => 'thumbnails/existing.jpg']);
        $generated = Video::factory()->create(['cover_path' => 'covers/'.Str::uuid().'.jpg']);
        $updatedAt = $uploaded->updated_at->toISOString();
        $this->mock(VideoThumbnailService::class)
            ->shouldReceive('generate')->once()
            ->with($uploaded->cover_path, VideoThumbnailService::DISPLAY_WIDTH, 'images/display')
            ->andReturn('images/display/imported.jpg');

        $this->artisan('video-images:import-covers')
            ->expectsOutput('Imported 1 cover(s); skipped 1 generated or missing; 0 failed.')
            ->assertSuccessful();

        $uploaded->refresh();
        $image = $uploaded->images->sole();
        $this->assertSame($image->id, $uploaded->cover_image_id);
        $this->assertSame('images/display/imported.jpg', $image->display_path);
        $this->assertSame('thumbnails/existing.jpg', $image->thumbnail_path);
        $this->assertNull($uploaded->cover_path);
        $this->assertSame($updatedAt, $uploaded->updated_at->toISOString());
        $this->assertDatabaseHas('sync_changes', ['entity_type' => 'video', 'entity_id' => $uploaded->id]);
        $this->assertNotNull($generated->fresh()->cover_path);
        $this->assertCount(0, $generated->images);
    }

    /**
     * @return array<string, mixed>
     */
    public function test_product_can_be_saved_with_images_only(): void
    {
        $this->mock(VideoCoverService::class)->shouldNotReceive('generate');

        $response = $this->post('/api/videos', [
            ...$this->fields(),
            'images' => [UploadedFile::fake()->image('a.jpg')],
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.video_url', null)
            ->assertJsonPath('data.video_extension', null)
            ->assertJsonPath('data.video_file_available', false)
            ->assertJsonPath('data.video_size_bytes', 0)
            ->assertJsonCount(1, 'data.images');

        $video = Video::findOrFail($response->json('data.id'));
        $this->assertNull($video->video_path);
        $response->assertJsonPath('data.cover_url', route('videos.cover', $video, false));
        $this->getJson("/api/videos/{$video->id}/download")->assertNotFound();
    }

    public function test_product_needs_a_video_or_at_least_one_image(): void
    {
        $this->postJson('/api/videos', $this->fields())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('video');

        $video = Video::factory()->create();
        $this->putJson("/api/videos/{$video->id}", [...$this->fields($video), 'remove_video' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('video');
        $this->assertNotNull($video->fresh()->video_path);
    }

    public function test_video_can_be_removed_when_the_product_has_images(): void
    {
        $this->mock(VideoCoverService::class)->shouldNotReceive('generate');
        $video = Video::factory()->create();
        $image = VideoImage::factory()->for($video)->create();
        Storage::disk('s3')->put($video->video_path, 'video');

        $this->putJson("/api/videos/{$video->id}", [...$this->fields($video), 'remove_video' => true])
            ->assertOk()
            ->assertJsonPath('data.video_url', null)
            ->assertJsonPath('data.cover_image_id', $image->id);

        $this->assertNull($video->fresh()->video_path);
        Storage::disk('s3')->assertMissing($video->video_path);
    }

    private function fields(?Video $video = null): array
    {
        return [
            'category_id' => $video?->category_id ?? Category::factory()->create()->id,
            'product_code' => $video?->product_code ?? 'IMG-1',
            'product_name' => $video?->product_name ?? 'Image Product',
            'normal_price' => '10.000',
            'wholesale_price' => '8.000',
        ];
    }
}
