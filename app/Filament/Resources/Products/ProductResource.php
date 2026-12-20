<?php

namespace App\Filament\Resources\Products;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\ProductImagesRelationManager;
use App\Filament\Resources\Products\Schemas\ProductForm;
use App\Filament\Resources\Products\Tables\ProductsTable;
use App\Services\TokenikoDirectSyncService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Modules\Product\Models\Product;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $navigationLabel = 'محصولات';

    protected static string|\UnitEnum|null $navigationGroup = 'مدیریت کالا';

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return 'محصول';
    }

    public static function getPluralModelLabel(): string
    {
        return 'محصولات';
    }

    public static function form(Schema $schema): Schema
    {
        return ProductForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProductsTable::configure($table);
    }

    public static function tapsiSalesAction(): Action
    {
        return Action::make('toggleTapsiSales')
            ->label(fn (Product $record): string => $record->tapsi_sales_paused
                ? 'فعال‌سازی مجدد فروش تپسی شاپ'
                : 'توقف فروش تپسی شاپ')
            ->icon(fn (Product $record): string => $record->tapsi_sales_paused ? 'heroicon-o-play' : 'heroicon-o-pause')
            ->color(fn (Product $record): string => $record->tapsi_sales_paused ? 'success' : 'danger')
            ->visible(fn (Product $record): bool => filled($record->tapsi_product_id))
            ->authorize(fn (Product $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->badge(fn (Product $record): string => $record->tapsi_sales_sync_pending
                ? 'در انتظار ارسال'
                : ($record->tapsi_sales_paused ? 'متوقف' : 'فعال'))
            ->requiresConfirmation()
            ->action(function (Product $record, TokenikoDirectSyncService $sync): void {
                $paused = ! $record->tapsi_sales_paused;
                $success = $sync->setTapsiSalesPaused($record, $paused);

                if ($success) {
                    Notification::make()
                        ->title($paused ? 'فروش محصول در تپسی شاپ متوقف شد.' : 'توقف فروش محصول در تپسی شاپ رفع شد.')
                        ->success()
                        ->send();
                } else {
                    Notification::make()
                        ->title('ارسال فوری وضعیت فروش به تپسی شاپ انجام نشد.')
                        ->body('وضعیت ذخیره شده است و در همگام‌سازی بعدی مجدداً ارسال خواهد شد.')
                        ->warning()
                        ->send();
                }
            });
    }

    public static function getRelations(): array
    {
        return [
            ProductImagesRelationManager::make(),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }
}
