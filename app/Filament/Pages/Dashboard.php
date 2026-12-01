<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Widgets\CategorySpending;
use App\Filament\Widgets\LatestReceipts;
use App\Filament\Widgets\PipelineStatus;
use App\Filament\Widgets\SpendingOverview;
use App\Filament\Widgets\TimeToBuy;
use Filament\Pages\Dashboard as BaseDashboard;

/**
 * The home page: did the pipeline work, what was spent, what is running out,
 * and what came in last. Listed explicitly so the order is fixed and a widget
 * made for another page never lands here by discovery.
 */
class Dashboard extends BaseDashboard
{
    public function getWidgets(): array
    {
        return [
            PipelineStatus::class,
            SpendingOverview::class,
            CategorySpending::class,
            TimeToBuy::class,
            LatestReceipts::class,
        ];
    }

    public function getColumns(): int|array
    {
        return ['default' => 1, 'lg' => 2];
    }
}
