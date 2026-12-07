<?php

namespace App\Support\Youtube;

use App\Models\Channel;
use App\Models\Video;
use App\Support\StoresPublicThumbnail;
use Carbon\Carbon;
use DateInterval;
use Google\Service\YouTube;
use Illuminate\Support\Str;

class CatalogVideoImporter
{
    public function __construct(private readonly StoresPublicThumbnail $thumbnails) {}

    public static function durationSeconds(YouTube\Video $video): int
    {
        $interval = new DateInterval($video->contentDetails?->duration ?: 'PT0S');

        return ($interval->d * 24 + $interval->h) * 3600 + $interval->i * 60 + $interval->s;
    }

    public function store(Channel $channel, YouTube\Video $video, int $durationSeconds, ?Video $existing = null): Video
    {
        $thumbnail = $existing?->getRawOriginal('thumbnail');
        if (! $thumbnail || Str::isUrl($thumbnail)) {
            $thumbnail = $this->thumbnails->replaceFromUrls(
                VideoThumbnail::urls($video->snippet), $thumbnail, 'thumbnails/videos', $video->id,
            );
        }

        // Канал автора становится основным источником вместо плейлиста.
        $ownerId = $existing?->channel_id ?? $channel->id;
        if (! $channel->is_playlist && $existing?->channel?->is_playlist) {
            $ownerId = $channel->id;
        }

        $attributes = [
            'channel_id' => $ownerId,
            'name' => $video->snippet->title,
            'description' => $video->snippet->description,
            'thumbnail' => $thumbnail,
            'duration_seconds' => $durationSeconds,
            'view_count' => (int) ($video->statistics->viewCount ?? 0),
            'published_at' => Carbon::parse($video->snippet->publishedAt),
        ];
        if ($existing) {
            $existing->update($attributes);
            $stored = $existing;
        } else {
            // Если второй импорт уже создал запись, сохраняем её источник и состояние.
            $stored = Video::withoutGlobalScopes()->firstOrCreate(['external_id' => $video->id], $attributes);
        }
        if (! $stored->removed_at) {
            $channel->includeVideos([$stored->id]);
        }

        return $stored;
    }
}
