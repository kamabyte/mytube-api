<?php

namespace App\Console\Commands;

use App\Support\Youtube\ChannelImporter;
use App\Support\Youtube\ImportFailed;
use App\Support\Youtube\PopularVideoDownloads;
use Carbon\Carbon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('youtube:add-channel
    {channelUrl : The channel url}
    {--parse-popular : Download popular videos once when creating the channel}
    {--popular-limit= : Size of the popularity ranking (default 50)}
    {--parse-latest=1 : Toggle latest videos parser (default: 1, pass 0 to disable)}
    {--sync-from= : Set last_synced_at so the next parser run fetches videos newer than this date}
    {--playlist-id= : Instead of using main channel playlist id set your own}
    {--on-demand : Keep a catalog only, download videos when requested (switch back from the web)}'
)]
#[Description('Add youtube channel')]
class AddYoutubeChannel extends Command
{
    public function handle(ChannelImporter $importer): int
    {
        $popularLimit = PopularVideoDownloads::parseLimit($this->option('popular-limit') ?? PopularVideoDownloads::DEFAULT_LIMIT);
        if ($this->option('parse-popular') && $popularLimit === null) {
            $this->error('Enter a positive integer for --popular-limit.');

            return self::FAILURE;
        }

        $syncFromOption = $this->option('sync-from');
        $syncFrom = null;

        if ($syncFromOption !== null) {
            try {
                $syncFrom = Carbon::parse($syncFromOption);
            } catch (\Exception $e) {
                $this->error("Invalid --sync-from date: {$syncFromOption}");

                return self::FAILURE;
            }
        }

        try {
            $importer->importChannel(
                channelUrl: $this->argument('channelUrl'),
                parseLatest: (bool) $this->option('parse-latest'),
                popularLimit: $this->option('parse-popular') ? $popularLimit : null,
                syncFrom: $syncFrom,
                playlistId: $this->option('playlist-id'),
                // Без флага режим не трогаем: повторное добавление его не сбрасывает.
                downloadOnDemand: $this->option('on-demand') ?: null,
            );
        } catch (ImportFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
