<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\MediaStorageService;
use App\Services\SyncChangeService;
use App\Services\VideoThumbnailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class GenerateVideoThumbnails extends Command
{
    protected $signature = 'video-thumbnails:generate
        {ids?* : Only process these video IDs}
        {--force : Replace existing thumbnails too}';

    protected $description = 'Generate small thumbnails from video covers';

    public function handle(VideoThumbnailService $thumbnails, SyncChangeService $syncChanges, MediaStorageService $media): int
    {
        $generated = 0;
        $failed = 0;
        $ids = $this->argument('ids');
        $query = Video::query()
            ->whereNotNull('cover_path')
            ->when($ids, fn ($query) => $query->whereKey($ids));
        if (! $this->option('force')) {
            $query->whereNull('thumbnail_path');
        }

        $query->orderBy('id')->each(function (Video $video) use ($thumbnails, $syncChanges, $media, &$generated, &$failed) {
            try {
                $oldThumbnailPath = $video->thumbnail_path;
                $thumbnailPath = $thumbnails->generate($video->cover_path);
                $video->timestamps = false;
                $video->update(['thumbnail_path' => $thumbnailPath]);
                $video->timestamps = true;
                $syncChanges->recordVideo($video->fresh());
                $media->delete($oldThumbnailPath);
                $generated++;
            } catch (\Throwable $error) {
                $failed++;
                $this->error("Video {$video->id}: {$error->getMessage()}");
                Log::warning('Failed to generate video thumbnail.', ['video_id' => $video->id, 'exception' => $error]);
            }
        });

        $this->info("Generated {$generated} thumbnail(s); {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
