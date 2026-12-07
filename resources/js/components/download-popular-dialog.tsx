import { useForm } from '@inertiajs/react';
import { Download, Loader2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { DEFAULT_POPULAR_LIMIT, PopularVideoLimit } from '@/components/popular-video-limit';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import type { ChannelSummary } from '@/types';

export function DownloadPopularDialog({ channel }: { channel: ChannelSummary }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ popular_limit: DEFAULT_POPULAR_LIMIT });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`/channels/${channel.id}/popular-downloads`, {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={(value) => {
            if (form.processing) return;
            if (value) {
                form.reset();
                form.clearErrors();
            }
            setOpen(value);
        }}>
            <DialogTrigger asChild>
                <Button
                    variant="secondary"
                    className="rounded-full"
                    disabled={channel.sync_paused}
                    title={channel.sync_paused ? 'Возобновите обновление канала, чтобы загрузить популярные видео.' : undefined}
                >
                    <Download />
                    Скачать популярные видео
                </Button>
            </DialogTrigger>
            <DialogContent className="rounded-2xl sm:max-w-sm">
                <form onSubmit={submit} className="contents">
                    <DialogHeader>
                        <DialogTitle>Скачать популярные видео</DialogTitle>
                        <DialogDescription>
                            Проверим рейтинг «{channel.name}» по просмотрам на YouTube. В очередь попадут только недостающие видео из выбранного топа.
                        </DialogDescription>
                    </DialogHeader>
                    <PopularVideoLimit value={form.data.popular_limit} onChange={(value) => form.setData('popular_limit', value)} error={form.errors.popular_limit} />
                    <DialogFooter>
                        <Button type="button" variant="secondary" className="rounded-full" disabled={form.processing} onClick={() => setOpen(false)}>Отмена</Button>
                        <Button type="submit" className="rounded-full" disabled={form.processing}>
                            {form.processing && <Loader2 className="animate-spin" />}
                            Скачать
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
