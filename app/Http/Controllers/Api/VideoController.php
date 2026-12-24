<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Video;
use App\Models\VideoSortData;
use App\Services\MediaStorageService;
use App\Services\SyncChangeService;
use App\Services\VideoCoverService;
use App\Services\VideoImageService;
use App\Services\VideoSortService;
use App\Services\VideoThumbnailService;
use App\Support\SyncPayload;
use App\Support\SystemErrorLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VideoController extends Controller
{
    public function __construct(
        private readonly VideoSortService $videoSorts,
        private readonly VideoCoverService $videoCovers,
        private readonly VideoThumbnailService $videoThumbnails,
        private readonly VideoImageService $videoImages,
        private readonly SyncChangeService $syncChanges,
        private readonly MediaStorageService $mediaStorage,
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $sortData = VideoSortData::query()
            ->selectRaw('video_id, MIN(category_order) as category_order, MIN(video_order) as video_order')
            ->groupBy('video_id');
        $videos = Video::query()
            ->with('images')
            ->leftJoinSub($sortData, 'video_sort', 'video_sort.video_id', '=', 'videos.id')
            ->select('videos.*')
            ->when($request->integer('category_id'), fn ($query, $id) => $query->where('videos.category_id', $id))
            ->when($request->string('search')->trim()->toString(), function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('videos.product_code', 'like', "%{$search}%")
                        ->orWhere('videos.product_name', 'like', "%{$search}%")
                        ->orWhere('videos.description', 'like', "%{$search}%");
                });
            })
            ->orderByRaw('COALESCE(video_sort.category_order, 2147483647)')
            ->orderByRaw('COALESCE(video_sort.video_order, 2147483647)')
            ->orderBy('videos.id')
            ->paginate(min($request->integer('per_page', 24), 100));
        $data = collect($videos->items())->map(fn (Video $video) => SyncPayload::video($video, $request->user()));
        $meta = [
            'current_page' => $videos->currentPage(),
            'last_page' => $videos->lastPage(),
            'total' => $videos->total(),
        ];

        return response()->json(['data' => $data, 'meta' => $meta]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $imageFiles = $request->file('images', []);
        $imagePlan = $this->videoImages->plan(null, $this->imageOrder($request, $data), count($imageFiles), $data['cover_image'] ?? null);
        unset($data['images'], $data['image_order'], $data['cover_image']);
        $videoFile = $request->file('video');
        $this->ensureHasMedia($videoFile !== null, $imagePlan);
        $coverFile = $request->file('cover');
        $videoPath = $videoFile?->store('videos', 's3');
        $coverPath = $coverFile?->store('covers', 's3');
        if (! $coverPath && $imagePlan['order'] === [] && $videoPath) {
            try {
                $coverPath = $this->videoCovers->generate($videoPath);
            } catch (\Throwable $error) {
                SystemErrorLogger::record($error, $request);
            }
        }
        $thumbnailPath = $this->thumbnailFor($coverPath, $request);
        $storedImages = [];
        try {
            $storedImages = $this->videoImages->store($imageFiles);
            $video = DB::transaction(function () use ($data, $videoFile, $videoPath, $coverPath, $thumbnailPath, $imagePlan, $storedImages) {
                $video = Video::create([
                    ...$data,
                    'video_path' => $videoPath,
                    'cover_path' => $coverPath,
                    'thumbnail_path' => $thumbnailPath,
                    'video_size_bytes' => $videoFile?->getSize() ?? 0,
                    'video_file_available' => $videoPath !== null,
                    'cover_file_available' => $coverPath !== null,
                ]);
                $this->videoSorts->createFor($video);
                $this->videoImages->apply($video, $imagePlan, $storedImages);
                $video = $video->fresh();
                $this->syncChanges->recordVideo($video);

                return $video;
            });
        } catch (\Throwable $error) {
            $this->mediaStorage->delete([$videoPath, $coverPath, $thumbnailPath]);
            $this->videoImages->discard($storedImages);
            throw $error;
        }

        $payload = SyncPayload::video($video);

        return response()->json(['data' => $payload], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Video $video): JsonResponse
    {
        $payload = SyncPayload::video($video, $request->user());

        return response()->json(['data' => $payload]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Video $video): JsonResponse
    {
        $data = $this->validated($request, $video);
        $newVideo = $request->file('video');
        $newCover = $request->file('cover');
        $removeCover = (bool) ($data['remove_cover'] ?? false);
        $removeVideo = ! $newVideo && $video->video_path !== null && (bool) ($data['remove_video'] ?? false);
        $imageFiles = $request->file('images', []);
        $imagePlan = $this->videoImages->plan($video, $this->imageOrder($request, $data), count($imageFiles), $data['cover_image'] ?? null);
        $this->ensureHasMedia($newVideo !== null || ($video->video_path !== null && ! $removeVideo), $imagePlan);
        unset($data['remove_cover'], $data['remove_video'], $data['images'], $data['image_order'], $data['cover_image']);
        $newVideoPath = $newVideo?->store('videos', 's3');
        $newCoverPath = $newCover?->store('covers', 's3');
        $oldVideoPath = $video->video_path;
        $oldCoverPath = $video->cover_path;
        $oldThumbnailPath = $video->thumbnail_path;
        $previousCategoryId = (int) $video->category_id;
        $coverSource = $newVideoPath ?? ($removeVideo ? null : $oldVideoPath);
        $needsGeneratedCover = $newVideoPath || $removeCover || (! $oldCoverPath && $imagePlan['order'] === []);
        if (! $newCoverPath && $needsGeneratedCover && $coverSource) {
            try {
                $newCoverPath = $this->videoCovers->generate($coverSource);
                $removeCover = false;
            } catch (\Throwable $error) {
                SystemErrorLogger::record($error, $request);
                if ($newVideoPath) {
                    $removeCover = true;
                }
            }
        }
        $newThumbnailPath = $this->thumbnailFor($newCoverPath, $request);
        $storedImages = [];
        $removedImageFiles = [];

        try {
            $storedImages = $this->videoImages->store($imageFiles);
            $video = DB::transaction(function () use ($video, $data, $newVideo, $newVideoPath, $removeVideo, $newCoverPath, $newThumbnailPath, $removeCover, $previousCategoryId, $imagePlan, $storedImages, &$removedImageFiles) {
                $videoPath = $newVideoPath ?? ($removeVideo ? null : $video->video_path);
                $coverPath = $newCoverPath ?? $video->cover_path;
                $thumbnailPath = $newCoverPath ? $newThumbnailPath : $video->thumbnail_path;
                if ($removeCover) {
                    $coverPath = null;
                    $thumbnailPath = null;
                }
                $videoSize = $newVideo?->getSize() ?? ($removeVideo ? 0 : $video->video_size_bytes);

                $video->update([
                    ...$data,
                    'video_path' => $videoPath,
                    'cover_path' => $coverPath,
                    'thumbnail_path' => $thumbnailPath,
                    'video_size_bytes' => $videoSize,
                    'video_file_available' => $videoPath !== null && ($newVideoPath ? true : $video->video_file_available),
                    'cover_file_available' => $coverPath === null
                        ? true
                        : ($newCoverPath ? true : $video->cover_file_available),
                ]);
                $this->videoSorts->move($video, $previousCategoryId);
                $removedImageFiles = $this->videoImages->apply($video, $imagePlan, $storedImages);
                $video = $video->fresh();
                $this->syncChanges->recordVideo($video);

                return $video;
            });
        } catch (\Throwable $error) {
            $this->mediaStorage->delete([$newVideoPath, $newCoverPath, $newThumbnailPath]);
            $this->videoImages->discard($storedImages);
            throw $error;
        }
        $this->mediaStorage->delete($removedImageFiles);
        if ($newVideoPath || $removeVideo) {
            $this->mediaStorage->delete($oldVideoPath);
        }
        if ($newCoverPath || $removeCover) {
            $this->mediaStorage->delete([$oldCoverPath, $oldThumbnailPath]);
        }

        $payload = SyncPayload::video($video);

        return response()->json(['data' => $payload]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Video $video): JsonResponse
    {
        $id = $video->id;
        DB::transaction(function () use ($video, $id) {
            $this->videoSorts->deleteFor($video);
            $video->delete();
            $this->syncChanges->deleteVideo($id);
        });

        return response()->json(status: 204);
    }

    /**
     * Generate a thumbnail for a stored cover; a failure is logged and leaves the video without one.
     */
    private function thumbnailFor(?string $coverPath, Request $request): ?string
    {
        if (! $coverPath) {
            return null;
        }

        try {
            return $this->videoThumbnails->generate($coverPath);
        } catch (\Throwable $error) {
            SystemErrorLogger::record($error, $request);

            return null;
        }
    }

    /**
     * The requested image order: null keeps the current images, and an empty
     * image_order field (multipart cannot send an empty array) removes them all.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    private function imageOrder(Request $request, array $data): ?array
    {
        if (! $request->exists('image_order')) {
            return null;
        }

        return array_values($data['image_order'] ?? []);
    }

    /**
     * A product needs a video or at least one image.
     *
     * @param  array{order: list<string>, cover: string|null}  $imagePlan
     */
    private function ensureHasMedia(bool $hasVideo, array $imagePlan): void
    {
        if (! $hasVideo && $imagePlan['order'] === []) {
            throw ValidationException::withMessages([
                'video' => 'Pilih minimal satu gambar atau video produk.',
            ]);
        }
    }

    private function validated(Request $request, ?Video $video = null): array
    {
        return $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->whereNull('deleted_at')],
            'product_code' => ['required', 'string', 'max:100'],
            'product_name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'normal_price' => ['required', 'string', 'max:100'],
            'wholesale_price' => ['required', 'string', 'max:100'],
            'video' => ['nullable', 'file', 'mimetypes:video/mp4,video/quicktime,video/webm', 'max:512000'],
            'remove_video' => ['nullable', 'boolean'],
            'cover' => ['nullable', 'image', 'max:10240'],
            'remove_cover' => ['nullable', 'boolean'],
            'images' => ['nullable', 'array', 'max:'.VideoImageService::MAX_IMAGES],
            'images.*' => ['image', 'max:10240'],
            'image_order' => ['nullable', 'array', 'max:'.VideoImageService::MAX_IMAGES],
            'image_order.*' => ['string', 'regex:/^(existing|new):\d+$/'],
            'cover_image' => ['nullable', 'string', 'regex:/^(existing|new):\d+$/'],
        ]);
    }
}
