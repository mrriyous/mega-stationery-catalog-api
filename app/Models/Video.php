<?php

namespace App\Models;

use App\Traits\AppActivityLog;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'category_id',
    'product_code',
    'product_name',
    'description',
    'normal_price',
    'wholesale_price',
    'video_path',
    'cover_path',
    'thumbnail_path',
    'cover_image_id',
    'video_size_bytes',
    'video_file_available',
    'cover_file_available',
])]
class Video extends Model
{
    use AppActivityLog, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'cover_image_id' => 'integer',
            'video_size_bytes' => 'integer',
            'video_file_available' => 'boolean',
            'cover_file_available' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(VideoImage::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The image chosen as cover, or the first image when none is chosen.
     */
    public function coverImage(): ?VideoImage
    {
        return $this->images->firstWhere('id', $this->cover_image_id) ?? $this->images->first();
    }

    /**
     * Stored files that can be served as the grid cover, smallest first.
     * A product image wins over the cover generated from the video.
     *
     * @return list<string>
     */
    public function coverFiles(): array
    {
        $image = $this->coverImage();
        $files = $image
            ? [$image->thumbnail_path, $image->display_path, $image->path]
            : [$this->thumbnail_path, $this->cover_path];

        return array_values(array_filter($files));
    }

    /**
     * Whether the grid cover can be served: product images always count,
     * the generated cover only while its file is known to exist.
     */
    public function hasServableCover(): bool
    {
        if ($this->coverImage()) {
            return true;
        }

        return $this->cover_path !== null && $this->cover_file_available;
    }
}
