<?php

namespace App\Services;

use App\Support\Ffmpeg;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

class VideoThumbnailService
{
    public const WIDTH = 480;

    public function __construct(private readonly MediaStorageService $media) {}

    /**
     * Create a small JPEG thumbnail from a stored cover and return its storage path.
     */
    public function generate(string $coverPath): string
    {
        $thumbnailPath = 'thumbnails/'.Str::uuid().'.jpg';
        $directory = sys_get_temp_dir().'/ms-thumbnails-'.Str::uuid();
        $absoluteCoverPath = $directory.'/source.'.(pathinfo($coverPath, PATHINFO_EXTENSION) ?: 'jpg');
        $absoluteThumbnailPath = $directory.'/thumbnail.jpg';

        try {
            if (! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new RuntimeException('Unable to create a temporary thumbnail directory.');
            }
            $source = $this->media->disk()->readStream($coverPath);
            $destination = fopen($absoluteCoverPath, 'wb');
            if (! is_resource($source) || ! is_resource($destination)) {
                throw new RuntimeException('Unable to read the source cover.');
            }
            try {
                stream_copy_to_stream($source, $destination);
            } finally {
                fclose($source);
                fclose($destination);
            }

            $process = new Process([
                Ffmpeg::binary(),
                '-hide_banner', '-loglevel', 'error', '-y',
                '-i', $absoluteCoverPath,
                '-frames:v', '1', '-vf', "scale='min(".self::WIDTH.",iw)':-2", '-q:v', '4',
                $absoluteThumbnailPath,
            ]);
            $process->setTimeout(60);
            $process->run();
            if (! $process->isSuccessful() || ! is_file($absoluteThumbnailPath) || filesize($absoluteThumbnailPath) === 0) {
                throw new RuntimeException('FFmpeg could not generate the thumbnail: '.$process->getErrorOutput());
            }

            $thumbnail = fopen($absoluteThumbnailPath, 'rb');
            if (! is_resource($thumbnail)) {
                throw new RuntimeException('Unable to store the generated thumbnail.');
            }
            try {
                if (! $this->media->disk()->put($thumbnailPath, $thumbnail, ['visibility' => 'private'])) {
                    throw new RuntimeException('Unable to store the generated thumbnail.');
                }
            } finally {
                fclose($thumbnail);
            }
        } finally {
            @unlink($absoluteCoverPath);
            @unlink($absoluteThumbnailPath);
            @rmdir($directory);
        }

        return $thumbnailPath;
    }
}
