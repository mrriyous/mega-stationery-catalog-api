<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A product needs a video or at least one image, so the video is optional.
     */
    public function up(): void
    {
        Schema::table('videos', function (Blueprint $table) {
            $table->string('video_path')->nullable()->change();
            $table->unsignedBigInteger('video_size_bytes')->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('videos', function (Blueprint $table) {
            $table->string('video_path')->nullable(false)->change();
            $table->unsignedBigInteger('video_size_bytes')->default(null)->change();
        });
    }
};
