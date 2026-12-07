<?php

namespace App\Jobs;

use App\Models\Channel;
use App\Support\Youtube\PopularVideoDownloads;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DownloadPopularVideos implements ShouldQueue
{
    use Queueable;

    public const string QUEUE = 'popular-videos';

    public bool $deleteWhenMissingModels = true;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public Channel $channel, public int $limit)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(PopularVideoDownloads $downloads): void
    {
        if (! $this->channel->sync_paused && ! $this->channel->isWatchLater()) {
            $downloads->run($this->channel, $this->limit);
        }
    }
}
