<?php

namespace Database\Factories;

use App\Models\Video;
use App\Models\VideoImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VideoImage>
 */
class VideoImageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->uuid();

        return [
            'video_id' => Video::factory(),
            'path' => "images/{$name}.jpg",
            'display_path' => "images/display/{$name}.jpg",
            'thumbnail_path' => "thumbnails/{$name}.jpg",
            'sort_order' => 0,
        ];
    }
}
