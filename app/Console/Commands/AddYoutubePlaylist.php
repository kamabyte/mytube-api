<?php

namespace App\Console\Commands;

use App\Support\Youtube\ChannelImporter;
use App\Support\Youtube\ImportFailed;
use App\Support\Youtube\PopularVideoDownloads;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('youtube:add-playlist
    {playlistUrl : The playlist url or its id}
    {--name= : Override the title (default: the playlist title)}
    {--thumbnail= : Override the artwork url (default: the source channel avatar)}
    {--source-channel= : The channel the videos belong to (default: the owner of the first video)}
    {--parse-popular : Download popular videos once when creating the playlist}
    {--popular-limit= : Size of the popularity ranking (default 50)}
    {--parse-latest=1 : Toggle latest videos parser (default: 1, pass 0 to disable)}
    {--on-demand : Keep a catalog only, download videos when requested (switch back from the web)}'
)]
#[Description('Add a youtube playlist as a channel')]
class AddYoutubePlaylist extends Command
{
    public function handle(ChannelImporter $importer): int
    {
        $popularLimit = PopularVideoDownloads::parseLimit($this->option('popular-limit') ?? PopularVideoDownloads::DEFAULT_LIMIT);
        if ($this->option('parse-popular') && $popularLimit === null) {
            $this->error('Enter a positive integer for --popular-limit.');

            return self::FAILURE;
        }

        try {
            $importer->importPlaylist(
                playlistUrl: $this->argument('playlistUrl'),
                name: $this->option('name'),
                thumbnail: $this->option('thumbnail'),
                sourceChannel: $this->option('source-channel'),
                parseLatest: (bool) $this->option('parse-latest'),
                popularLimit: $this->option('parse-popular') ? $popularLimit : null,
                warn: fn (string $message) => $this->warn($message),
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
