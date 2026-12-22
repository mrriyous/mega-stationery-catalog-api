<?php

namespace App\Support;

final class Ffmpeg
{
    /**
     * Resolve the FFmpeg executable from config or common install locations.
     */
    public static function binary(): string
    {
        $configured = (string) config('media.ffmpeg_binary', 'ffmpeg');
        if ($configured !== 'ffmpeg') {
            return $configured;
        }
        foreach (['/opt/homebrew/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/usr/bin/ffmpeg'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return 'ffmpeg';
    }
}
