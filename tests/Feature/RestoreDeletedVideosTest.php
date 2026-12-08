<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\SyncChange;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoSortData;
use App\Services\SyncChangeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RestoreDeletedVideosTest extends TestCase
{
    use RefreshDatabase;

    private const string DELETED_SINCE = '2026-12-05 02:07:01';

    public function test_restores_videos_deleted_since_cutoff_and_publishes_them_to_sync(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $category = Category::factory()->create();
        $deletedBeforeCutoff = $this->deletedVideo($category, 'OLD-1', '2026-12-05 02:07:00');
        $deletedAtCutoff = $this->deletedVideo($category, 'CUT-1', self::DELETED_SINCE);
        $deletedAfterCutoff = $this->deletedVideo($category, 'NEW-1', '2026-12-06 10:00:00');
        $cursor = SyncChange::max('id');

        $this->artisan('videos:restore', ['deleted_since' => self::DELETED_SINCE])
            ->expectsOutput('Restored 2; skipped re-uploaded 0; blocked by deleted category 0.')
            ->assertSuccessful();

        $this->assertSoftDeleted($deletedBeforeCutoff);
        $this->assertNotSoftDeleted($deletedAtCutoff);
        $this->assertNotSoftDeleted($deletedAfterCutoff);
        $this->assertEqualsCanonicalizing(
            [$deletedAtCutoff->id, $deletedAfterCutoff->id],
            VideoSortData::where('category_id', $category->id)->pluck('video_id')->all(),
        );

        $changes = collect($this->getJson("/api/sync?cursor={$cursor}")->assertOk()->json('changes'));
        $videoChanges = $changes->where('entity_type', 'video');
        $this->assertEqualsCanonicalizing([$deletedAtCutoff->id, $deletedAfterCutoff->id], $videoChanges->pluck('entity_id')->all());
        $this->assertSame(['upsert'], $videoChanges->pluck('action')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(
            [$deletedAtCutoff->id, $deletedAfterCutoff->id],
            $changes->where('entity_type', 'video_sort')->pluck('entity_id')->all(),
        );
    }

    public function test_skips_videos_whose_product_code_was_reuploaded(): void
    {
        $category = Category::factory()->create();
        $deleted = $this->deletedVideo($category, 'PEN-01', '2026-12-06 10:00:00');
        Video::factory()->for($category)->create(['product_code' => 'PEN-01']);

        $this->artisan('videos:restore', ['deleted_since' => self::DELETED_SINCE])
            ->expectsOutput("Skip video {$deleted->id} (PEN-01): an active video already uses this product code.")
            ->assertSuccessful();

        $this->assertSoftDeleted($deleted);
    }

    public function test_restores_only_latest_deleted_copy_of_a_product_code(): void
    {
        $category = Category::factory()->create();
        $olderCopy = $this->deletedVideo($category, 'PEN-02', '2026-12-05 03:00:00');
        $latestCopy = $this->deletedVideo($category, 'PEN-02', '2026-12-06 03:00:00');

        $this->artisan('videos:restore', ['deleted_since' => self::DELETED_SINCE])->assertSuccessful();

        $this->assertNotSoftDeleted($latestCopy);
        $this->assertSoftDeleted($olderCopy);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $deleted = $this->deletedVideo(Category::factory()->create(), 'PEN-03', '2026-12-06 10:00:00');
        $syncChangeCount = SyncChange::count();

        $this->artisan('videos:restore', ['deleted_since' => self::DELETED_SINCE, '--dry-run' => true])
            ->expectsOutput("Would restore video {$deleted->id} (PEN-03).")
            ->assertSuccessful();

        $this->assertSoftDeleted($deleted);
        $this->assertSame($syncChangeCount, SyncChange::count());
    }

    public function test_reports_videos_whose_category_is_deleted(): void
    {
        $category = Category::factory()->create();
        $deleted = $this->deletedVideo($category, 'PEN-04', '2026-12-06 10:00:00');
        $category->delete();

        $this->artisan('videos:restore', ['deleted_since' => self::DELETED_SINCE])
            ->expectsOutput("Video {$deleted->id} (PEN-04): category {$category->id} is deleted; restore it first.")
            ->assertFailed();

        $this->assertSoftDeleted($deleted);
    }

    public function test_limit_restores_only_the_most_recently_deleted_videos(): void
    {
        $category = Category::factory()->create();
        $earlier = $this->deletedVideo($category, 'PEN-05', '2026-12-05 03:00:00');
        $latest = $this->deletedVideo($category, 'PEN-06', '2026-12-06 03:00:00');

        $this->artisan('videos:restore', ['deleted_since' => self::DELETED_SINCE, '--limit' => 1])
            ->expectsOutput('Restored 1; skipped re-uploaded 0; blocked by deleted category 0.')
            ->assertSuccessful();

        $this->assertNotSoftDeleted($latest);
        $this->assertSoftDeleted($earlier);
    }

    public function test_rejects_invalid_limit(): void
    {
        $this->artisan('videos:restore', ['deleted_since' => self::DELETED_SINCE, '--limit' => '0'])->assertExitCode(2);
    }

    public function test_rejects_invalid_datetime(): void
    {
        $this->artisan('videos:restore', ['deleted_since' => 'not-a-date'])->assertExitCode(2);
    }

    private function deletedVideo(Category $category, string $productCode, string $deletedAt): Video
    {
        $video = Video::factory()->for($category)->create(['product_code' => $productCode]);
        $video->forceFill(['deleted_at' => $deletedAt])->save();
        app(SyncChangeService::class)->deleteVideo($video->id);

        return $video;
    }
}
