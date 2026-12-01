<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\DashboardService;
use Filament\Widgets\Widget;

/**
 * The quickest way to see the reader invented nothing: the totals here should
 * match the paper.
 */
class LatestReceipts extends Widget
{
    /** Cheap queries: render with the page rather than as a placeholder. */
    protected static bool $isLazy = false;

    private const LIMIT = 5;

    protected string $view = 'filament.widgets.latest-receipts';

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        return ['receipts' => app(DashboardService::class)->recentReceipts(self::LIMIT)];
    }
}
