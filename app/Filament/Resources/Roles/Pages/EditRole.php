<?php

namespace App\Filament\Resources\Roles\Pages;

use App\Enums\Role;
use App\Filament\Resources\Roles\RoleResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    protected static ?string $title = 'ویرایش نقش';

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->label('حذف نقش')
                ->visible(fn (): bool => (auth()->user()?->isAdmin() ?? false)
                    && ($this->record->name !== Role::Admin->value)),
        ];
    }
}
