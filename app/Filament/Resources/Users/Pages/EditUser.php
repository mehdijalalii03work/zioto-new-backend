<?php

namespace App\Filament\Resources\Users\Pages;

use App\Enums\Role;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role as RoleModel;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected static ?string $title = 'ویرایش کاربر';

    public function form(Schema $schema): Schema
    {
        return UserForm::configure($schema);
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->label('حذف کاربر'),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (empty($data['password'])) {
            unset($data['password']);
        }

        return $data;
    }

    private function guardAgainstRemovingAdminRole(): void
    {
        if (! array_key_exists('roles', $this->data)) {
            return;
        }

        $adminRoleId = RoleModel::where('name', Role::Admin->value)->value('id');

        $originalHasAdminRole = in_array((int) $adminRoleId, $this->originalRoleIds, true);

        if (! $originalHasAdminRole) {
            return;
        }

        $newRoleIds = array_map('intval', (array) ($this->data['roles'] ?? []));
        $newHasAdminRole = in_array((int) $adminRoleId, $newRoleIds, true);

        if ($newHasAdminRole) {
            return;
        }

        $isSelf = $this->record->is(auth()->user());
        $isLastAdmin = User::query()
            ->withoutTenantScope()
            ->role(Role::Admin->value)
            ->whereKeyNot($this->record->getKey())
            ->doesntExist();

        if ($isSelf || $isLastAdmin) {
            throw ValidationException::withMessages([
                'data.roles' => 'حذف نقش ادمین از این کاربر مجاز نیست.',
            ]);
        }
    }

    protected function beforeValidate(): void
    {
        $this->originalRoleIds = $this->record
            ->roles()
            ->pluck('roles.id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        $this->guardAgainstRemovingAdminRole();
    }

    /** @var list<int> */
    protected array $originalRoleIds = [];
}
