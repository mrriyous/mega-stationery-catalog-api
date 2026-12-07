<?php

namespace App\Jobs;

use App\Models\CatalogExport;
use App\Models\Video;
use App\Services\CatalogExportWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class GenerateCatalogExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $exportId) {}

    public function handle(CatalogExportWriter $writer): void
    {
        $export = CatalogExport::findOrFail($this->exportId);
        $maxVideoId = (int) (Video::query()->max('id') ?? 0);
        $total = Video::query()->where('id', '<=', $maxVideoId)->count();
        $export->update(['status' => 'running', 'total_items' => $total, 'processed_items' => 0]);

        $localPath = tempnam(sys_get_temp_dir(), 'catalog_export_');
        if ($localPath === false) {
            throw new RuntimeException('Could not create temporary catalog export.');
        }

        try {
            $processed = $writer->write($localPath, $maxVideoId, function (int $count) use ($export): void {
                $export->update(['processed_items' => $count]);
            });
            $path = 'catalog-exports/'.$export->id.'.xlsx';
            $stream = fopen($localPath, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Could not read catalog export.');
            }
            try {
                $stored = Storage::disk('s3')->put($path, $stream, [
                    'visibility' => 'private',
                    'ContentType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ]);
                if (! $stored) {
                    throw new RuntimeException('Could not store catalog export.');
                }
            } finally {
                fclose($stream);
            }
            $export->update([
                'status' => 'completed',
                'processed_items' => $processed,
                'total_items' => $processed,
                'file_path' => $path,
            ]);
        } finally {
            @unlink($localPath);
        }
    }

    public function failed(?Throwable $exception): void
    {
        CatalogExport::whereKey($this->exportId)->update(['status' => 'failed']);
    }
}
