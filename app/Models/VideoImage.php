<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'video_id',
    'path',
    'display_path',
    'thumbnail_path',
    'sort_order',
])]
class VideoImage extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'video_id' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class);
    }

    /**
     * The file shown in the detail carousel: the resized copy when it exists.
     */
    public function displayFile(): string
    {
        return $this->display_path ?? $this->path;
    }

    /**
     * Every stored file of this image, for deletion.
     *
     * @return list<string>
     */
    public function files(): array
    {
        return array_values(array_filter([$this->path, $this->display_path, $this->thumbnail_path]));
    }
}
