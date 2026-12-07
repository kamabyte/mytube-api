<?php

use App\Jobs\DownloadPopularVideos;
use App\Models\Channel;
use App\Models\Video;
use Google\Service\YouTube;
use Google\Service\YouTube\PlaylistItemListResponse;
use Google\Service\YouTube\Resource\PlaylistItems;
use Google\Service\YouTube\Resource\Videos;
use Google\Service\YouTube\VideoListResponse;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/** @param  array<string, int>  $views  Videos in uploads-playlist order. */
function popularYoutube(array $views, array $overrides = []): YouTube
{
    $items = Mockery::mock(PlaylistItems::class);
    $items->shouldReceive('listPlaylistItems')->andReturnUsing(function (string $part, array $params) use ($views) {
        expect($params['playlistId'])->toBe('UU-top');
        $offset = (int) $params['pageToken'];
        $page = array_slice(array_keys($views), $offset, 50);

        return new PlaylistItemListResponse([
            'items' => array_map(fn ($id) => ['snippet' => ['resourceId' => ['videoId' => $id]]], $page),
            'nextPageToken' => $offset + 50 < count($views) ? (string) ($offset + 50) : null,
        ]);
    });

    $videos = Mockery::mock(Videos::class);
    $videos->shouldReceive('listVideos')->andReturnUsing(function (string $part, array $params) use ($views, $overrides) {
        $ids = explode(',', $params['id']);
        expect(count($ids))->toBeLessThanOrEqual(50);

        return new VideoListResponse(['items' => array_map(fn ($id) => array_replace_recursive([
            'id' => $id,
            'snippet' => ['title' => $id, 'publishedAt' => '2020-01-01T00:00:00Z', 'liveBroadcastContent' => 'none'],
            'contentDetails' => ['duration' => 'PT10M'],
            'statistics' => ['viewCount' => (string) $views[$id]],
        ], $overrides[$id] ?? []), $ids)]);
    });

    $youtube = Mockery::mock(YouTube::class);
    $youtube->playlistItems = $items;
    $youtube->videos = $videos;
    app()->instance(YouTube::class, $youtube);

    return $youtube;
}

it('processes a single requested ranking and downloads only missing videos within its limit', function (): void {
    config(['queue.default' => 'database']);
    $channel = Channel::create([
        'name' => 'Top', 'external_id' => 'UC-top', 'uploads_playlist_id' => 'UU-top',
        'parse_latest' => false, 'download_on_demand' => true, 'last_synced_at' => '2026-01-01',
    ]);
    $playlist = Channel::create(['name' => 'Playlist', 'external_id' => 'PL-other', 'is_playlist' => true]);
    $downloaded = Video::withoutGlobalScopes()->create([
        'channel_id' => $playlist->id, 'name' => 'Saved', 'external_id' => 'saved', 'is_downloaded' => true, 'file_size' => 123,
    ]);
    $queued = Video::withoutGlobalScopes()->create([
        'channel_id' => $channel->id, 'name' => 'Queued', 'external_id' => 'queued', 'download_requested_at' => now()->subDay(),
    ]);
    $catalog = Video::withoutGlobalScopes()->create(['channel_id' => $channel->id, 'name' => 'Catalog', 'external_id' => 'catalog']);
    $views = array_fill_keys(array_map(fn ($i) => "old-{$i}", range(1, 50)), 1)
        + ['queued' => 90, 'catalog' => 80, 'fresh' => 70, 'below' => 60, 'saved' => 100];
    $youtube = popularYoutube($views);
    $consumer = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command, DownloadPopularVideos::QUEUE));
    $process = fn () => $this->artisan('queue:work', ['--queue' => DownloadPopularVideos::QUEUE, '--once' => true, '--sleep' => 0])->assertSuccessful();
    $url = "/channels/{$channel->id}/popular-downloads";

    expect($consumer->filtersPass(app()))->toBeFalse();
    $this->post($url, ['popular_limit' => 4])->assertRedirect();
    $youtube->playlistItems->shouldNotHaveReceived('listPlaylistItems');
    expect($consumer->filtersPass(app()))->toBeTrue();
    $process();

    $fresh = Video::catalog()->where('external_id', 'fresh')->sole();
    $downloaded->refresh();
    expect($fresh->download_requested_at)->not->toBeNull()
        ->and($catalog->fresh()->download_requested_at)->not->toBeNull()
        ->and($queued->fresh()->download_requested_at)->toEqual($queued->download_requested_at)
        ->and($downloaded->download_requested_at)->toBeNull()
        ->and($downloaded->file_size)->toBe(123)
        ->and($downloaded->channel_id)->toBe($playlist->id)
        ->and($downloaded->channels()->whereKey($channel->id)->exists())->toBeTrue()
        ->and(Video::catalog()->count())->toBe(4)
        ->and($consumer->filtersPass(app()))->toBeFalse();

    $this->travel(2)->hours();
    $this->post($url, ['popular_limit' => 4])->assertRedirect();
    $process();
    expect($fresh->fresh()->download_requested_at)->toEqual($fresh->download_requested_at)
        ->and(Video::catalog()->count())->toBe(4);

    $views['below'] = 999;
    popularYoutube($views);
    $this->post($url, ['popular_limit' => 1])->assertRedirect();
    $process();
    expect(Video::catalog()->where('external_id', 'below')->sole()->download_requested_at)->not->toBeNull()
        ->and($channel->fresh()->last_synced_at->toDateString())->toBe('2026-01-01')
        ->and($channel->fresh()->download_on_demand)->toBeTrue();
});

it('requests ten missing from the default top fifty and supports a larger ranking on the next run', function (): void {
    $channel = Channel::create(['name' => 'Top', 'external_id' => 'UC-top', 'uploads_playlist_id' => 'UU-top', 'download_on_demand' => true]);
    $views = [];
    foreach (range(1, 60) as $rank) {
        $id = "video-{$rank}";
        $views[$id] = 1000 - $rank;
        if ($rank <= 40) {
            Video::withoutGlobalScopes()->create(['channel_id' => $channel->id, 'name' => $id, 'external_id' => $id, 'is_downloaded' => true]);
        }
    }
    popularYoutube($views);
    $url = "/channels/{$channel->id}/popular-downloads";

    $this->post($url)->assertRedirect();
    expect(Video::catalog()->awaitingDownload()->count())->toBe(10)
        ->and(Video::catalog()->count())->toBe(50);

    $this->post($url, ['popular_limit' => 55])->assertRedirect();
    expect(Video::catalog()->awaitingDownload()->count())->toBe(15)
        ->and(Video::catalog()->where('external_id', 'video-55')->exists())->toBeTrue()
        ->and(Video::catalog()->where('external_id', 'video-56')->exists())->toBeFalse()
        ->and(Video::query()->whereNotNull('download_requested_at')->exists())->toBeFalse();
});

it('respects removal, unavailability, active downloads and duration filters on a manual run', function (): void {
    $channel = Channel::create(['name' => 'Top', 'external_id' => 'UC-top', 'uploads_playlist_id' => 'UU-top', 'auto_download_from' => now()]);
    $removed = Video::withoutGlobalScopes()->create(['channel_id' => $channel->id, 'name' => 'Removed', 'external_id' => 'removed', 'removed_at' => now()]);
    $unavailable = Video::withoutGlobalScopes()->create(['channel_id' => $channel->id, 'name' => 'Unavailable', 'external_id' => 'unavailable', 'is_unavailable' => true]);
    $active = Video::withoutGlobalScopes()->create(['channel_id' => $channel->id, 'name' => 'Active', 'external_id' => 'active']);
    $active->downloadRuns()->create(['started_at' => now()]);
    popularYoutube(['removed' => 99, 'unavailable' => 98, 'active' => 97, 'short' => 96, 'long' => 95, 'live' => 94, 'wanted' => 93, 'outside' => 92], [
        'short' => ['contentDetails' => ['duration' => 'PT30S']],
        'long' => ['contentDetails' => ['duration' => 'PT10H']],
        'live' => ['snippet' => ['liveBroadcastContent' => 'live']],
    ]);

    $this->artisan('youtube:parse-videos', ['--channel' => $channel->id, '--popular' => true, '--limit' => 4])
        ->expectsOutputToContain('Запрошено скачиваний: 1')->assertSuccessful();

    expect($removed->fresh()->removed_at)->not->toBeNull()
        ->and($removed->fresh()->download_requested_at)->toBeNull()
        ->and($unavailable->fresh()->download_requested_at)->toBeNull()
        ->and($active->fresh()->download_requested_at)->toBeNull()
        ->and(Video::catalog()->where('external_id', 'wanted')->awaitingDownload()->exists())->toBeTrue()
        ->and(Video::withoutGlobalScopes()->count())->toBe(4);
});

it('does not refresh old popular subscriptions in the scheduled parser', function (): void {
    Channel::create(['name' => 'Legacy', 'external_id' => 'UC-top', 'parse_popular' => true, 'parse_latest' => false]);
    $youtube = popularYoutube([]);
    Queue::fake();

    $this->artisan('youtube:parse-videos')->assertSuccessful();
    $this->artisan('youtube:parse-videos', ['--popular' => true])->assertFailed();
    $youtube->playlistItems->shouldNotHaveReceived('listPlaylistItems');
    Queue::assertNothingPushed();
});

it('validates a positive whole limit before importing or queuing', function ($invalid): void {
    Queue::fake();
    $channel = Channel::create(['name' => 'Top', 'external_id' => 'UC-top']);
    $this->post('/channels', ['url' => '@new', 'parse_popular' => true, 'popular_limit' => $invalid])->assertSessionHasErrors('popular_limit');
    $this->post("/channels/{$channel->id}/popular-downloads", ['popular_limit' => $invalid])->assertSessionHasErrors('popular_limit');
    Queue::assertNothingPushed();
})->with([0, -1, 1.5, 'abc', '']);

it('accepts a default limit on a channel and respects paused and watch-later sources', function (): void {
    Queue::fake();
    $channel = Channel::create(['name' => 'Top', 'external_id' => 'UC-top']);
    $this->post("/channels/{$channel->id}/popular-downloads")->assertRedirect();
    Queue::assertPushed(DownloadPopularVideos::class, fn ($job) => $job->channel->is($channel) && $job->limit === 50);

    $channel->update(['sync_paused' => true]);
    $this->post("/channels/{$channel->id}/popular-downloads")->assertSessionHasErrors('popular_limit');
    $watchLater = Channel::create(['name' => 'Watch Later', 'external_id' => Channel::WATCH_LATER_ID]);
    $this->post("/channels/{$watchLater->id}/popular-downloads")->assertNotFound();
    Queue::assertPushedTimes(DownloadPopularVideos::class, 1);
});
