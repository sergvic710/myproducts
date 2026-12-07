<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductResource\Pages;
use App\Models\Product;
use App\Models\ProductGroup;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-shopping-cart';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            Select::make('category_id')
                ->relationship('category', 'name')
                ->required(),
            Select::make('product_group_id')
                ->label('Group')
                ->helperText('What it is across shops, for the shopping list. Empty: predicted on its own.')
                ->relationship('group', 'name')
                ->searchable()
                ->preload()
                ->createOptionForm([TextInput::make('name')->required()->maxLength(255)]),
            Toggle::make('favorite')
                ->label('Favorite')
                ->helperText('Show it in the bot\'s /fav with its last prices.'),
            Toggle::make('shoplist')
                ->label('Time to buy')
                ->helperText('Remind me when this runs out (dashboard and the bot\'s /shoplist). For a group, ticking any of its products is enough.'),
            Select::make('unit_id')
                ->relationship('unit', 'name')
                ->required(),
            TextInput::make('count')->numeric()->default(1),
            TextInput::make('product_link_shop')->maxLength(64),
            SpatieMediaLibraryFileUpload::make('image')
                ->collection('image')
                ->image(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                SpatieMediaLibraryImageColumn::make('image')->collection('image'),
                TextColumn::make('name')->searchable()->sortable(),
                ToggleColumn::make('favorite')->label('Favorite')->sortable(),
                ToggleColumn::make('shoplist')->label('Time to buy')->sortable(),
                TextColumn::make('group.name')->label('Group')->searchable()->sortable()->placeholder('—'),
                TextColumn::make('category.name')->sortable(),
                TextColumn::make('unit.name')->sortable(),
                TextColumn::make('count')->sortable(),
            ])
            ->filters([
                TernaryFilter::make('favorite')->label('Favorite'),
                TernaryFilter::make('shoplist')->label('Time to buy'),
                SelectFilter::make('product_group_id')->label('Group')->relationship('group', 'name')->searchable(),
                Filter::make('no_group')
                    ->label('Without a group')
                    ->query(fn (Builder $query): Builder => $query->whereNull('product_group_id')),
            ])
            ->toolbarActions([
                BulkAction::make('favorite')
                    ->label('Add to favorites')
                    ->icon('heroicon-o-star')
                    ->action(fn (Collection $records) => $records->each(fn (Product $p) => $p->update(['favorite' => true])))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('unfavorite')
                    ->label('Remove from favorites')
                    ->icon('heroicon-o-star')
                    ->color('gray')
                    ->action(fn (Collection $records) => $records->each(fn (Product $p) => $p->update(['favorite' => false])))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('watch')
                    ->label('Add to Time to buy')
                    ->icon('heroicon-o-bell')
                    ->action(fn (Collection $records) => $records->each(fn (Product $p) => $p->update(['shoplist' => true])))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('unwatch')
                    ->label('Remove from Time to buy')
                    ->icon('heroicon-o-bell-slash')
                    ->color('gray')
                    ->action(fn (Collection $records) => $records->each(fn (Product $p) => $p->update(['shoplist' => false])))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('setGroup')
                    ->label('Set group')
                    ->icon('heroicon-o-rectangle-stack')
                    ->schema([
                        Select::make('group')
                            ->label('Group (empty = none)')
                            ->options(fn () => ProductGroup::orderBy('name')->pluck('name', 'id'))
                            ->searchable(),
                    ])
                    ->action(function (Collection $records, array $data): void {
                        $records->each(fn (Product $p) => $p->update([
                            'product_group_id' => $data['group'] ? (int) $data['group'] : null,
                            'grouped_at' => now(),
                        ]));
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getWidgets(): array
    {
        return [ProductResource\Widgets\PriceHistory::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}
