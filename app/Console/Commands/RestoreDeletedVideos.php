<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\SyncChangeService;
use App\Services\VideoSortService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RestoreDeletedVideos extends Command
{
    protected $signature = 'videos:restore
        {deleted_since : Restore videos deleted at or after this UTC datetime, e.g. "2026-12-05 02:07:01"}
        {--limit= : Stop after restoring this many videos, e.g. 1 to try a single video first}
        {--dry-run : List what would be restored without changing anything}';

    protected $description = 'Restore videos deleted since a UTC datetime whose product code has not been re-uploaded';

    public function handle(VideoSortService $videoSorts, SyncChangeService $syncChanges): int
    {
        try {
            $deletedSince = CarbonImmutable::parse($this->argument('deleted_since'), 'UTC');
        } catch (\Throwable) {
            $this->error('Provide deleted_since as a valid UTC datetime, e.g. "2026-12-05 02:07:01".');

            return self::INVALID;
        }

        $limit = $this->option('limit');
        if ($limit !== null && filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('Provide --limit as a positive whole number.');

            return self::INVALID;
        }
        $limit = $limit === null ? null : (int) $limit;

        $isDryRun = (bool) $this->option('dry-run');
        $claimedProductCodes = [];
        $restored = 0;
        $reuploaded = 0;
        $blocked = 0;

        /**
         * Most recently deleted first, so when one product code was deleted more than once
         * the latest version wins and older copies are skipped as already present.
         */
        $candidates = Video::onlyTrashed()
            ->where('deleted_at', '>=', $deletedSince)
            ->with(['category' => fn ($query) => $query->withTrashed()])
            ->orderByDesc('deleted_at')
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $video) {
            if ($limit !== null && $restored >= $limit) {
                break;
            }

            $productCodeKey = mb_strtolower(trim($video->product_code));
            if (isset($claimedProductCodes[$productCodeKey])
                || Video::where('product_code', $video->product_code)->exists()) {
                $reuploaded++;
                $this->line("Skip video {$video->id} ({$video->product_code}): an active video already uses this product code.");

                continue;
            }

            if ($video->category === null || $video->category->trashed()) {
                $blocked++;
                $this->error("Video {$video->id} ({$video->product_code}): category {$video->category_id} is deleted; restore it first.");

                continue;
            }

            $claimedProductCodes[$productCodeKey] = true;
            $restored++;
            $this->line(($isDryRun ? 'Would restore' : 'Restored')." video {$video->id} ({$video->product_code}).");

            if (! $isDryRun) {
                DB::transaction(function () use ($video, $videoSorts, $syncChanges): void {
                    $video->restore();
                    $videoSorts->createFor($video);
                    $syncChanges->recordVideo($video->fresh());
                });
            }
        }

        $this->info(
            ($isDryRun ? '[dry run] ' : '')
            ."Restored {$restored}; skipped re-uploaded {$reuploaded}; blocked by deleted category {$blocked}.",
        );

        return $blocked === 0 ? self::SUCCESS : self::FAILURE;
    }
}
