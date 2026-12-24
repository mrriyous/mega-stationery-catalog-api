<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\SyncChangeService;
use App\Services\VideoThumbnailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportCoversAsVideoImages extends Command
{
    /**
     * Covers generated from a video frame are named covers/{uuid}.jpg; they stay as the fallback cover.
     */
    private const GENERATED_COVER = '#^covers/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.jpg$#';

    protected $signature = 'video-images:import-covers
        {ids?* : Only import these video IDs}';

    protected $description = 'Turn each uploaded cover into the first product image and make it the cover';

    public function handle(VideoThumbnailService $thumbnails, SyncChangeService $syncChanges): int
    {
        $ids = $this->argument('ids');
        $imported = 0;
        $skipped = 0;
        $failed = 0;

        Video::query()
            ->whereNotNull('cover_path')
            ->whereDoesntHave('images')
            ->when($ids, fn ($query) => $query->whereKey($ids))
            ->eachById(function (Video $video) use ($thumbnails, $syncChanges, &$imported, &$skipped, &$failed) {
                if (preg_match(self::GENERATED_COVER, $video->cover_path) || ! $video->cover_file_available) {
                    $skipped++;

                    return;
                }

                try {
                    $displayPath = $this->resize($thumbnails, $video, VideoThumbnailService::DISPLAY_WIDTH, 'images/display');
                    $thumbnailPath = $video->thumbnail_path
                        ?? $this->resize($thumbnails, $video, VideoThumbnailService::WIDTH, 'thumbnails');

                    DB::transaction(function () use ($video, $displayPath, $thumbnailPath, $syncChanges) {
                        $image = $video->images()->create([
                            'path' => $video->cover_path,
                            'display_path' => $displayPath,
                            'thumbnail_path' => $thumbnailPath,
                            'sort_order' => 0,
                        ]);
                        $video->timestamps = false;
                        $video->update(['cover_image_id' => $image->id, 'cover_path' => null, 'thumbnail_path' => null]);
                        $video->timestamps = true;
                        $syncChanges->recordVideo($video->fresh());
                    });
                    $imported++;
                } catch (\Throwable $error) {
                    $failed++;
                    $this->error("Video {$video->id}: {$error->getMessage()}");
                    Log::warning('Failed to import cover as video image.', ['video_id' => $video->id, 'exception' => $error]);
                }
            });

        $this->info("Imported {$imported} cover(s); skipped {$skipped} generated or missing; {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function resize(VideoThumbnailService $thumbnails, Video $video, int $width, string $folder): ?string
    {
        try {
            return $thumbnails->generate($video->cover_path, $width, $folder);
        } catch (\Throwable $error) {
            $this->warn("Video {$video->id}: resize to {$width}px failed: {$error->getMessage()}");
            Log::warning('Failed to resize imported cover.', ['video_id' => $video->id, 'exception' => $error]);

            return null;
        }
    }
}
