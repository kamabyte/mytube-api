<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Jobs\DownloadPopularVideos;
use App\Models\Channel;
use App\Support\Toast;
use App\Support\Youtube\PopularVideoDownloads;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PopularVideoDownloadController extends Controller
{
    public function store(Request $request, Channel $channel): RedirectResponse
    {
        abort_if($channel->isWatchLater(), 404);
        $request->validate(
            ['popular_limit' => ['sometimes', 'required', 'integer', 'min:1']],
            ['popular_limit.*' => PopularVideoDownloads::INVALID_LIMIT],
        );
        if ($channel->sync_paused) {
            return back()->withErrors(['popular_limit' => 'Возобновите обновление канала, чтобы загрузить популярные видео.']);
        }

        $limit = $request->integer('popular_limit', PopularVideoDownloads::DEFAULT_LIMIT);
        DownloadPopularVideos::dispatch($channel, $limit);
        Toast::success("Принята заявка на топ-{$limit}", 'Проверим рейтинг на YouTube и поставим недостающие видео в очередь.');

        return back();
    }
}
