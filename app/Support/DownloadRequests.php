<?php

namespace App\Support;

use App\Models\Video;

/**
 * Запросы на скачивание видео из каталога — общие для веба и JSON API ТВ-клиентов.
 * Воркер берёт запрошенные первыми, в порядке запросов (mytube-workers, DbJobSource).
 */
class DownloadRequests
{
    /**
     * Ставит видео в очередь. Повторный запрос не отодвигает его в конец,
     * скачанное не трогает.
     *
     * @throws VideoUnavailable
     */
    public function request(Video $video, bool $retryUnavailable = false): void
    {
        if (DownloadState::of($video) === DownloadState::UNAVAILABLE) {
            if (! $retryUnavailable) {
                throw new VideoUnavailable;
            }

            Video::catalog()->whereKey($video->id)
                ->where('is_downloaded', false)
                ->where('is_unavailable', true)
                ->update(['is_unavailable' => false, 'download_requested_at' => now()]);

            return;
        }

        $this->requestMany([$video->id]);
    }

    /** @param  list<int>  $videoIds */
    public function requestMany(array $videoIds): int
    {
        return Video::catalog()->whereKey($videoIds)
            ->where('is_downloaded', false)
            ->where('is_unavailable', false)
            ->whereNull('download_requested_at')
            ->whereDoesntHave('downloadRuns', fn ($query) => $query->running())
            ->update(['download_requested_at' => now()]);
    }

    /**
     * Снимает запрос. Начатую загрузку воркер доведёт до конца, а видео
     * канала с автоскачиванием останется в очереди и так.
     *
     * @return bool false — снимать было нечего
     */
    public function cancel(Video $video): bool
    {
        if ($video->is_downloaded || ! $video->download_requested_at) {
            return false;
        }

        $video->download_requested_at = null;
        $video->save();

        return true;
    }
}
