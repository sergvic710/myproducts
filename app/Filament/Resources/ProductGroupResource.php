<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductGroupResource\Pages;
use App\Models\Product;
use App\Models\ProductGroup;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

/**
 * Product groups: what the shopping list predicts on. Rename, merge two that
 * mean the same thing, or delete one (its products simply lose the group).
 */
class ProductGroupResource extends Resource
{
    protected static ?string $model = ProductGroup::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $navigationLabel = 'Product groups';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255)->unique(ignoreRecord: true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('products_count')->counts('products')->label('Products')->sortable(),
                TextColumn::make('products.name')
                    ->label('Product names')
                    ->listWithLineBreaks()
                    ->limitList(5)
                    ->expandableLimitedList(),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
                Action::make('merge')
                    ->label('Merge into…')
                    ->icon('heroicon-o-arrows-pointing-in')
                    ->schema(fn (ProductGroup $record): array => [
                        Select::make('target')
                            ->label('Move all its products into')
                            ->options(ProductGroup::whereKeyNot($record->id)->orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->required(),
                    ])
                    ->action(function (ProductGroup $record, array $data): void {
                        DB::transaction(function () use ($record, $data): void {
                            Product::where('product_group_id', $record->id)
                                ->update(['product_group_id' => (int) $data['target'], 'grouped_at' => now()]);
                            $record->delete();
                        });

                        Notification::make()->title('Merged')->success()->send();
                    }),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProductGroups::route('/'),
            'create' => Pages\CreateProductGroup::route('/create'),
            'edit' => Pages\EditProductGroup::route('/{record}/edit'),
        ];
    }
}
