<?php

use App\Console\Commands\ParseYoutubeVideos;
use App\Jobs\DownloadPopularVideos;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;

Schedule::command(ParseYoutubeVideos::class)
    // Раз в минуту: каналы проверяются по RSS (без квоты API), плейлисты —
    // не чаще раза в 10 минут (ParseYoutubeVideos::PLAYLIST_INTERVAL_MINUTES).
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/schedule-youtube-parse-recent-videos.log'));

Schedule::command(ParseYoutubeVideos::class, ['--watch-later'])
    ->when(fn () => config('services.youtube.watch_later_enabled'))
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/schedule-youtube-watch-later.log'));

// Этот воркер запускается только при наличии разовых заявок на подборки.
Schedule::command('queue:work', ['--queue' => DownloadPopularVideos::QUEUE, '--stop-when-empty', '--timeout' => 0])
    ->everyMinute()
    ->when(fn () => Queue::size(DownloadPopularVideos::QUEUE) > 0)
    ->withoutOverlapping()
    ->runInBackground();
