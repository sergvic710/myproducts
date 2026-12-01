<?php

namespace App\Filament\Resources\HistoryResource\Pages;

use App\Filament\Resources\HistoryResource;
use App\Services\ImportHistoryService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListHistories extends ListRecords
{
    protected static string $resource = HistoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // What the old history/import page's button did. Dedupes on the
            // file name only, so after receipts:reset it would load every old
            // file again — hence the confirmation.
            Action::make('importDrive')
                ->label('Import from Google Drive')
                ->icon('heroicon-o-cloud-arrow-down')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Queues every receipt file in Google Drive that is not saved yet. After a receipts:reset this loads all old files again, including Lidl and S-ryhmä receipts the APIs already brought in.')
                ->action(function (): void {
                    $queued = ImportHistoryService::sync();

                    Notification::make()->title("Queued {$queued} receipt(s) for reading.")->success()->send();
                }),
            CreateAction::make(),
        ];
    }
}
