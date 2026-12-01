<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\MetricsService;
use Filament\Widgets\Widget;

/**
 * This month by category: bars in one hue, sorted, every value printed. A
 * doughnut here would ask the reader to compare a dozen angles.
 */
class CategorySpending extends Widget
{
    /** Cheap queries: render with the page rather than as a placeholder. */
    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.category-spending';

    protected function getViewData(): array
    {
        $byCategory = MetricsService::getTotalSumByCategory();

        return [
            'byCategory' => $byCategory,
            'total' => array_sum($byCategory),
            'max' => $byCategory !== [] ? max($byCategory) : 0.0,
            'month' => now()->format('F Y'),
        ];
    }
}
