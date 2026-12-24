<?php

namespace App\Services;

use App\Support\Ffmpeg;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

class VideoThumbnailService
{
    public const WIDTH = 480;

    public const DISPLAY_WIDTH = 1080;

    public function __construct(private readonly MediaStorageService $media) {}

    /**
     * Create a resized JPEG from a stored image and return its storage path.
     */
    public function generate(string $sourcePath, int $width = self::WIDTH, string $folder = 'thumbnails'): string
    {
        $directory = $this->temporaryDirectory();
        $absoluteSourcePath = $directory.'/source.'.(pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'jpg');

        try {
            $source = $this->media->disk()->readStream($sourcePath);
            $destination = fopen($absoluteSourcePath, 'wb');
            if (! is_resource($source) || ! is_resource($destination)) {
                throw new RuntimeException('Unable to read the source image.');
            }
            try {
                stream_copy_to_stream($source, $destination);
            } finally {
                fclose($source);
                fclose($destination);
            }

            return $this->fromFile($absoluteSourcePath, $width, $folder);
        } finally {
            @unlink($absoluteSourcePath);
            @rmdir($directory);
        }
    }

    /**
     * Create a resized JPEG from a local image file and return its storage path.
     */
    public function fromFile(string $absoluteSourcePath, int $width = self::WIDTH, string $folder = 'thumbnails'): string
    {
        $storagePath = $folder.'/'.Str::uuid().'.jpg';
        $directory = $this->temporaryDirectory();
        $absoluteOutputPath = $directory.'/output.jpg';

        try {
            $process = new Process([
                Ffmpeg::binary(),
                '-hide_banner', '-loglevel', 'error', '-y',
                '-i', $absoluteSourcePath,
                '-frames:v', '1', '-vf', "scale='min({$width},iw)':-2", '-q:v', '4',
                $absoluteOutputPath,
            ]);
            $process->setTimeout(60);
            $process->run();
            if (! $process->isSuccessful() || ! is_file($absoluteOutputPath) || filesize($absoluteOutputPath) === 0) {
                throw new RuntimeException('FFmpeg could not resize the image: '.$process->getErrorOutput());
            }

            $output = fopen($absoluteOutputPath, 'rb');
            if (! is_resource($output)) {
                throw new RuntimeException('Unable to store the resized image.');
            }
            try {
                if (! $this->media->disk()->put($storagePath, $output, ['visibility' => 'private'])) {
                    throw new RuntimeException('Unable to store the resized image.');
                }
            } finally {
                fclose($output);
            }
        } finally {
            @unlink($absoluteOutputPath);
            @rmdir($directory);
        }

        return $storagePath;
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().'/ms-thumbnails-'.Str::uuid();
        if (! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create a temporary image directory.');
        }

        return $directory;
    }
}
