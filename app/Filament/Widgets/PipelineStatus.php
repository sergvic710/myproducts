<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\DashboardService;
use Filament\Widgets\Widget;

/**
 * Did the pipeline work? The bot, the queue and the Wallet push all run with
 * nobody watching, so a receipt stuck in `jobs` is otherwise silent.
 */
class PipelineStatus extends Widget
{
    /** Cheap queries: render with the page rather than as a placeholder. */
    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.pipeline-status';

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        return ['pipeline' => app(DashboardService::class)->pipeline()];
    }
}
