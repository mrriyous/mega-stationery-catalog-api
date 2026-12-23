<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\SyncChangeService;
use Illuminate\Console\Command;

class ResyncVideoCovers extends Command
{
    protected $signature = 'video-covers:resync
        {ids?* : Only publish these video IDs}';

    protected $description = 'Publish a sync change for videos with thumbnails so devices download their cover again';

    public function handle(SyncChangeService $syncChanges): int
    {
        $ids = $this->argument('ids');
        $published = 0;

        Video::query()
            ->whereNotNull('thumbnail_path')
            ->when($ids, fn ($query) => $query->whereKey($ids))
            ->orderBy('id')
            ->each(function (Video $video) use ($syncChanges, &$published) {
                $syncChanges->recordVideo($video);
                $published++;
            });

        $this->info("Published {$published} cover update(s).");

        return self::SUCCESS;
    }
}
