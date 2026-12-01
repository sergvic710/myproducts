<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductResource\Pages;
use App\Models\Product;
use App\Models\ProductGroup;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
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
                TextColumn::make('group.name')->label('Group')->searchable()->sortable()->placeholder('—'),
                TextColumn::make('category.name')->sortable(),
                TextColumn::make('unit.name')->sortable(),
                TextColumn::make('count')->sortable(),
            ])
            ->filters([
                SelectFilter::make('product_group_id')->label('Group')->relationship('group', 'name')->searchable(),
                Filter::make('no_group')
                    ->label('Without a group')
                    ->query(fn (Builder $query): Builder => $query->whereNull('product_group_id')),
            ])
            ->toolbarActions([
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
