<?php

namespace App\Support;

use App\Models\Category;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoImage;
use Illuminate\Support\Carbon;

final class SyncPayload
{
    public static function category(Category $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'sort_order' => $category->sort_order,
            'updated_at' => $category->updated_at?->toISOString(),
        ];
    }

    /**
     * The server's catalog as a whole, so devices can show its size before
     * every product has synced.
     *
     * @return array{product_count: int, latest_updated_at: string|null}
     */
    public static function catalog(): array
    {
        $latestUpdatedAt = Video::query()->max('updated_at');

        return [
            'product_count' => Video::query()->count(),
            'latest_updated_at' => $latestUpdatedAt === null ? null : Carbon::parse($latestUpdatedAt)->toISOString(),
        ];
    }

    public static function video(Video $video, ?User $viewer = null): array
    {
        $access = $viewer?->priceAccess();
        $canViewNormal = ! $viewer || $access['normal_price_access'];
        $canViewWholesale = ! $viewer || $access['wholesale_price_access'];
        $coverFile = $video->coverFiles()[0] ?? null;
        $hasCover = $coverFile !== null && $video->hasServableCover();
        $coverImage = $video->coverImage();

        return [
            'id' => $video->id,
            'category_id' => $video->category_id,
            'product_code' => $video->product_code,
            'product_name' => $video->product_name,
            'description' => $video->description,
            'normal_price' => $canViewNormal ? $video->normal_price : null,
            'wholesale_price' => $canViewWholesale ? $video->wholesale_price : null,
            'video_size_bytes' => $video->video_size_bytes,
            'video_file_available' => $video->video_path !== null && $video->video_file_available,
            'cover_file_available' => $coverImage ? true : $video->cover_file_available,
            'video_extension' => $video->video_path ? pathinfo($video->video_path, PATHINFO_EXTENSION) : null,
            'cover_extension' => $coverFile ? pathinfo($coverFile, PATHINFO_EXTENSION) : null,
            'video_url' => $video->video_path ? route('videos.download', $video, false) : null,
            'cover_url' => $hasCover ? route('videos.cover', $video, false) : null,
            'cover_version' => $hasCover ? pathinfo($coverFile, PATHINFO_FILENAME) : null,
            'cover_image_id' => $coverImage?->id,
            'images' => $video->images->map(fn (VideoImage $image) => [
                'id' => $image->id,
                'sort_order' => $image->sort_order,
                'version' => pathinfo($image->displayFile(), PATHINFO_FILENAME),
                'url' => route('videos.images.show', [$video, $image], false),
            ])->values()->all(),
            'updated_at' => $video->updated_at?->toISOString(),
        ];
    }
}
