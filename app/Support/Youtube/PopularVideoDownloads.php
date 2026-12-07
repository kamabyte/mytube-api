<?php

namespace App\Support\Youtube;

use App\Models\Channel;
use App\Models\Video;
use App\Support\DownloadRequests;
use Google\Service\YouTube;
use RuntimeException;

class PopularVideoDownloads
{
    public const int DEFAULT_LIMIT = 50;

    public const string INVALID_LIMIT = 'Укажите целое число больше нуля.';

    public function __construct(
        private readonly YouTube $youtube,
        private readonly ChannelImporter $channels,
        private readonly CatalogVideoImporter $catalog,
        private readonly DownloadRequests $downloads,
    ) {}

    public static function parseLimit(mixed $value): ?int
    {
        $limit = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $limit === false ? null : $limit;
    }

    public function run(Channel $channel, int $limit): int
    {
        $playlistId = $this->channels->uploadsPlaylistId($channel)
            ?? throw new RuntimeException('Не удалось определить плейлист загрузок.');

        $top = $this->rankedVideos($playlistId, $limit);
        $localIds = [];
        foreach (array_chunk($top, 50, preserve_keys: true) as $page) {
            $known = Video::withoutGlobalScopes()->whereIn('external_id', array_keys($page))
                ->get(['id', 'external_id', 'removed_at', 'is_unavailable', 'view_count']);
            $knownIds = [];

            foreach ($known as $video) {
                $views = $page[$video->external_id];
                unset($page[$video->external_id]);
                if ($video->removed_at || $video->is_unavailable) {
                    continue;
                }

                if ($video->view_count !== $views) {
                    $video->update(['view_count' => $views]);
                }
                $knownIds[] = $video->id;
            }
            $channel->includeVideos($knownIds);
            array_push($localIds, ...$knownIds);

            if ($page === []) {
                continue;
            }
            $response = $this->youtube->videos->listVideos('snippet,contentDetails,statistics', [
                'id' => implode(',', array_keys($page)),
            ]);
            foreach ($response->getItems() as $video) {
                $duration = CatalogVideoImporter::durationSeconds($video);
                if (isset($page[$video->id]) && $this->eligible($video, $duration)) {
                    $localIds[] = $this->catalog->store($channel, $video, $duration)->id;
                }
            }
        }

        // Одна запись в очередь после получения всех страниц. Сбой YouTube на
        // последней странице не оставит частичную подборку ручных заявок.
        return $this->downloads->requestMany($localIds);
    }

    /** @return array<string, int> YouTube id => число просмотров в текущем рейтинге. */
    private function rankedVideos(string $playlistId, int $limit): array
    {
        $views = [];
        $token = null;
        do {
            $page = $this->youtube->playlistItems->listPlaylistItems('snippet', [
                'playlistId' => $playlistId,
                'maxResults' => 50,
                'pageToken' => $token,
                'fields' => 'nextPageToken,items(snippet/resourceId/videoId)',
            ]);
            $ids = [];
            foreach ($page->getItems() as $item) {
                if ($id = $item->snippet->resourceId->videoId ?? null) {
                    $ids[] = $id;
                }
            }
            $token = $page->getNextPageToken();
            if ($ids === []) {
                continue;
            }

            $response = $this->youtube->videos->listVideos('snippet,contentDetails,statistics', [
                'id' => implode(',', $ids),
                'fields' => 'items(id,snippet/liveBroadcastContent,contentDetails/duration,statistics/viewCount)',
            ]);
            foreach ($response->getItems() as $video) {
                if ($this->eligible($video, CatalogVideoImporter::durationSeconds($video))) {
                    $views[$video->id] = (int) ($video->statistics->viewCount ?? 0);
                }
            }
        } while ($token);

        arsort($views, SORT_NUMERIC);

        return array_slice($views, 0, $limit, preserve_keys: true);
    }

    private function eligible(YouTube\Video $video, int $duration): bool
    {
        // У подборки популярных исторически есть свой минимум в четыре минуты.
        return $duration >= max(4 * 60, config('app.videos.min_video_duration'))
            && $duration <= config('app.videos.max_video_duration')
            && ! in_array($video->snippet?->liveBroadcastContent, ['upcoming', 'live'], true);
    }
}
