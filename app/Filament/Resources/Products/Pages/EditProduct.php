<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected static ?string $title = 'ویرایش محصول';

    protected function getHeaderActions(): array
    {
        return [
            ProductResource::tapsiSalesAction(),
            DeleteAction::make()
                ->label('حذف محصول'),
        ];
    }
}
