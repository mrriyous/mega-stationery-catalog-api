<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\MediaStorageService;
use App\Services\SyncChangeService;
use App\Services\VideoCoverService;
use App\Services\VideoThumbnailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class GenerateMissingVideoCovers extends Command
{
    protected $signature = 'video-covers:generate {--force : Replace existing covers too}';

    protected $description = 'Generate server-side cover images from uploaded videos';

    public function handle(VideoCoverService $covers, VideoThumbnailService $thumbnails, SyncChangeService $syncChanges, MediaStorageService $media): int
    {
        $generated = 0;
        $failed = 0;
        $query = Video::query()->whereNotNull('video_path');
        if (! $this->option('force')) {
            $query->whereNull('cover_path');
        }

        $query->eachById(function (Video $video) use ($covers, $thumbnails, $syncChanges, $media, &$generated, &$failed) {
            try {
                $oldCoverPath = $video->cover_path;
                $oldThumbnailPath = $video->thumbnail_path;
                $coverPath = $covers->generate($video->video_path);
                $thumbnailPath = $this->thumbnailFor($thumbnails, $video, $coverPath);
                $video->timestamps = false;
                $video->update(['cover_path' => $coverPath, 'thumbnail_path' => $thumbnailPath]);
                $video->timestamps = true;
                $syncChanges->recordVideo($video->fresh());
                if ($oldCoverPath !== $coverPath) {
                    $media->delete([$oldCoverPath, $oldThumbnailPath]);
                }
                $generated++;
            } catch (\Throwable $error) {
                $failed++;
                $this->error("Video {$video->id}: {$error->getMessage()}");
                Log::warning('Failed to generate video cover.', ['video_id' => $video->id, 'exception' => $error]);
            }
        });

        $this->info("Generated {$generated} cover(s); {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Generate a thumbnail for the new cover; a failure is logged and leaves the video without one.
     */
    private function thumbnailFor(VideoThumbnailService $thumbnails, Video $video, string $coverPath): ?string
    {
        try {
            return $thumbnails->generate($coverPath);
        } catch (\Throwable $error) {
            $this->warn("Video {$video->id}: thumbnail failed: {$error->getMessage()}");
            Log::warning('Failed to generate video thumbnail.', ['video_id' => $video->id, 'exception' => $error]);

            return null;
        }
    }
}
