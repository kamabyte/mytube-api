<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Video;
use App\Support\DownloadRequests;
use App\Support\Toast;
use App\Support\VideoUnavailable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Запрос на скачивание видео из каталога (правила — в DownloadRequests).
 */
class DownloadRequestController extends Controller
{
    public function store(Video $catalogVideo, DownloadRequests $requests, Request $request): RedirectResponse
    {
        if ($catalogVideo->is_downloaded) {
            return back();
        }

        try {
            $requests->request($catalogVideo, retryUnavailable: $request->boolean('retry_unavailable'));
        } catch (VideoUnavailable) {
            Toast::error('Это видео не скачать', 'YouTube его не отдаёт: удалено, закрыто или недоступно в регионе.');

            return back();
        }

        Toast::success(
            'Видео в очереди на загрузку',
            'Когда видео будет готово, появится уведомление.',
            id: "download-queued-{$catalogVideo->id}",
        );

        return back();
    }

    public function destroy(Video $catalogVideo, DownloadRequests $requests): RedirectResponse
    {
        if ($requests->cancel($catalogVideo)) {
            Toast::success('Загрузка отменена');
        }

        return back();
    }
}
