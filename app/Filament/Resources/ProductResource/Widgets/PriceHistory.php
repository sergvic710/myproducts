<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProductResource\Widgets;

use App\Models\History;
use App\Models\Product;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Model;

/**
 * The unit price of one product over time, on its edit page — what the old
 * history/chart page showed for a product picked from a list.
 */
class PriceHistory extends ChartWidget
{
    /** Cheap queries: render with the page rather than as a placeholder. */
    protected static bool $isLazy = false;

    public ?Model $record = null;

    protected ?string $heading = 'Price history';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '300px';

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        if (! $this->record instanceof Product) {
            return ['datasets' => [], 'labels' => []];
        }

        // Positive lines only: a deposit refund or a discount row is not a price.
        $rows = History::query()
            ->with('shop')
            ->where('product_id', $this->record->id)
            ->where('total', '>', 0)
            ->orderBy('date')
            ->get();

        return [
            'datasets' => [[
                'label' => 'Unit price, €',
                'data' => $rows->map(fn (History $h): float => round((float) $h->price, 2))->all(),
                'borderColor' => '#2a78d6',
                'backgroundColor' => '#2a78d6',
            ]],
            'labels' => $rows->map(fn (History $h): string => substr((string) $h->date, 0, 10).' '.($h->shop?->name ?? ''))->all(),
        ];
    }
}
