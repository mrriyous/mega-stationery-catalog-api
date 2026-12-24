<?php

namespace App\Services;

use App\Models\Video;
use App\Models\VideoImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class VideoImageService
{
    public const MAX_IMAGES = 10;

    public function __construct(
        private readonly MediaStorageService $media,
        private readonly VideoThumbnailService $thumbnails,
    ) {}

    /**
     * Resolve and validate the requested image order and cover against the video's current images.
     * Tokens are "existing:{image id}" or "new:{upload index}". Without an order, current images
     * keep their order and new uploads are appended.
     *
     * @param  list<string>|null  $order
     * @return array{order: list<string>, cover: string|null}
     */
    public function plan(?Video $video, ?array $order, int $newCount, ?string $cover): array
    {
        $existingIds = $video ? $video->images()->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
        $order ??= [
            ...array_map(fn (int $id) => "existing:{$id}", $existingIds),
            ...array_map(fn (int $index) => "new:{$index}", $newCount > 0 ? range(0, $newCount - 1) : []),
        ];

        $usedNew = [];
        foreach ($order as $token) {
            [$kind, $key] = explode(':', $token);
            $key = (int) $key;
            if ($kind === 'existing' && ! in_array($key, $existingIds, true)) {
                throw ValidationException::withMessages(['image_order' => 'Gambar tidak ditemukan pada produk ini.']);
            }
            if ($kind === 'new') {
                if ($key >= $newCount) {
                    throw ValidationException::withMessages(['image_order' => 'Urutan gambar tidak sesuai dengan file yang diunggah.']);
                }
                $usedNew[] = $key;
            }
        }
        if (count($order) !== count(array_unique($order))) {
            throw ValidationException::withMessages(['image_order' => 'Urutan gambar berisi duplikat.']);
        }
        if (count($usedNew) !== $newCount) {
            throw ValidationException::withMessages(['image_order' => 'Setiap gambar baru harus ada di urutan gambar.']);
        }
        if (count($order) > self::MAX_IMAGES) {
            throw ValidationException::withMessages(['images' => 'Maksimal '.self::MAX_IMAGES.' gambar per produk.']);
        }
        if ($cover !== null && ! in_array($cover, $order, true)) {
            throw ValidationException::withMessages(['cover_image' => 'Cover harus salah satu gambar produk.']);
        }

        return ['order' => array_values($order), 'cover' => $cover];
    }

    /**
     * Store uploaded images with their carousel and grid sizes. A resize failure is reported
     * and the original is served instead.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array{path: string, display_path: string|null, thumbnail_path: string|null}>
     */
    public function store(array $files): array
    {
        $stored = [];
        try {
            foreach ($files as $file) {
                $stored[] = [
                    'path' => $file->store('images', 's3'),
                    'display_path' => $this->resize($file, VideoThumbnailService::DISPLAY_WIDTH, 'images/display'),
                    'thumbnail_path' => $this->resize($file, VideoThumbnailService::WIDTH, 'thumbnails'),
                ];
            }
        } catch (\Throwable $error) {
            $this->discard($stored);
            throw $error;
        }

        return $stored;
    }

    /**
     * Apply a plan from {@see plan()}: create new rows, reorder, drop omitted images and set the cover.
     * Returns the files of dropped images, to delete once the transaction has committed.
     *
     * @param  array{order: list<string>, cover: string|null}  $plan
     * @param  list<array{path: string, display_path: string|null, thumbnail_path: string|null}>  $stored
     * @return list<string>
     */
    public function apply(Video $video, array $plan, array $stored): array
    {
        $existing = $video->images()->get()->keyBy('id');
        $kept = [];
        foreach ($plan['order'] as $position => $token) {
            [$kind, $key] = explode(':', $token);
            if ($kind === 'existing') {
                $image = $existing->get((int) $key);
                $image->update(['sort_order' => $position]);
            } else {
                $image = $video->images()->create([...$stored[(int) $key], 'sort_order' => $position]);
            }
            $kept[$token] = $image;
        }

        $keptIds = array_map(fn (VideoImage $image) => $image->id, $kept);
        $removed = $existing->except($keptIds);
        VideoImage::query()->whereKey($removed->modelKeys())->delete();

        $coverImageId = $plan['cover'] !== null
            ? $kept[$plan['cover']]->id
            : (in_array($video->cover_image_id, $keptIds, true) ? $video->cover_image_id : null);
        $video->forceFill(['cover_image_id' => $coverImageId])->saveQuietly();
        $video->unsetRelation('images');

        return $removed->flatMap(fn (VideoImage $image) => $image->files())->values()->all();
    }

    /**
     * Delete the files of images that were stored but never saved.
     *
     * @param  list<array{path: string, display_path: string|null, thumbnail_path: string|null}>  $stored
     */
    public function discard(array $stored): void
    {
        $this->media->delete(array_merge(...array_map('array_values', $stored ?: [[]])));
    }

    private function resize(UploadedFile $file, int $width, string $folder): ?string
    {
        try {
            return $this->thumbnails->fromFile($file->getRealPath(), $width, $folder);
        } catch (\Throwable $error) {
            report($error);

            return null;
        }
    }
}
