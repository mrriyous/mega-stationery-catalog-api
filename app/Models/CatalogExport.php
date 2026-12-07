<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['user_id', 'status', 'total_items', 'processed_items', 'file_path'])]
class CatalogExport extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'total_items' => 'integer',
            'processed_items' => 'integer',
        ];
    }
}
