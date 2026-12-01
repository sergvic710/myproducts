<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\DashboardService;
use App\Services\ShoppingListService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** The numbers the whole thing exists for. */
class SpendingOverview extends StatsOverviewWidget
{
    /** Cheap queries: render with the page rather than as a placeholder. */
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $spending = app(DashboardService::class)->spending();
        $list = app(ShoppingListService::class)->due();

        $spent = Stat::make('Spent in '.$spending['month'], number_format($spending['total'], 2).' €');

        if ($spending['change'] === null) {
            // No baseline, no comparison: "+100%" against an empty month
            // would be an invented fact.
            $spent->description('No receipts in '.$spending['previousMonth'].' to compare');
        } else {
            $up = $spending['change'] > 0;
            $spent->description(sprintf(
                '%s %.1f%% vs %s (%s €)',
                $up ? '▲' : '▼',
                abs($spending['change']),
                $spending['previousMonth'],
                number_format($spending['previousTotal'], 2),
            ))->color($up ? 'danger' : 'success');
        }

        return [
            $spent,
            Stat::make('Receipts', (string) $spending['receipts'])->description('this month'),
            Stat::make('Average receipt', number_format($spending['averageReceipt'], 2).' €')
                ->description($spending['items'].' line items'),
            Stat::make('Running out', (string) count($list->overdue))
                ->description('overdue · '.count($list->dueSoon).' due soon')
                ->color(count($list->overdue) > 0 ? 'danger' : 'gray'),
        ];
    }
}
