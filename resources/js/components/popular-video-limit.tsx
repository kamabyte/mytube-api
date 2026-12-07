import { useId } from 'react';
import { Label } from '@/components/ui/label';

export const DEFAULT_POPULAR_LIMIT = '50';

export function PopularVideoLimit({ value, onChange, error }: { value: string; onChange: (value: string) => void; error?: string }) {
    const id = useId();

    return (
        <div className="space-y-1.5">
            <Label htmlFor={id}>Сколько видео проверить в топе</Label>
            <input
                id={id}
                type="number"
                min="1"
                step="1"
                required
                inputMode="numeric"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={!!error}
                aria-describedby={error ? `${id}-error` : undefined}
                className="h-10 w-full rounded-xl border border-input bg-transparent px-3.5 text-sm outline-none focus:border-ring focus:ring-4 focus:ring-ring/15 aria-invalid:border-destructive"
            />
            {error && <p id={`${id}-error`} className="text-sm text-destructive">{error}</p>}
        </div>
    );
}
