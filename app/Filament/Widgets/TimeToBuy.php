<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\ShoppingListService;
use Filament\Widgets\Widget;

/** The same prediction the bot's /shoplist runs on. */
class TimeToBuy extends Widget
{
    /** Cheap queries: render with the page rather than as a placeholder. */
    protected static bool $isLazy = false;

    /** Past this many it stops being something you glance at. */
    private const LIMIT = 8;

    protected string $view = 'filament.widgets.time-to-buy';

    protected function getViewData(): array
    {
        $list = app(ShoppingListService::class)->due();

        return [
            'list' => $list,
            'items' => array_slice($list->all(), 0, self::LIMIT),
        ];
    }
}
