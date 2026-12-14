<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Models\City;
use App\Models\UserAddress;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class AddressesRelationManager extends RelationManager
{
    protected static string $relationship = 'addresses';

    protected static ?string $title = 'آدرس‌ها';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(2)->schema([
                TextInput::make('label')->label('عنوان')->maxLength(50),
                TextInput::make('receiver_name')->label('نام گیرنده')->maxLength(100),
                TextInput::make('receiver_phone')->label('تلفن گیرنده')->maxLength(20),
                TextInput::make('receiver_national_code')->label('کد ملی گیرنده')->maxLength(10),
                Select::make('province_id')->label('استان')->relationship('province', 'name')->searchable()->live()
                    ->afterStateUpdated(fn ($set) => $set('city_id', null)),
                Select::make('city_id')->label('شهر')
                    ->options(fn ($get) => City::query()
                        ->where(function ($query) use ($get): void {
                            $query->where('province_id', $get('province_id'));

                            if (filled($get('city_id'))) {
                                $query->orWhereKey($get('city_id'));
                            }
                        })
                        ->orderBy('name')->pluck('name', 'id'))
                    ->searchable()->live(),
                TextInput::make('district')->label('منطقه')->maxLength(100),
                TextInput::make('postal_code')->label('کد پستی')->maxLength(20),
                Textarea::make('address_line')->label('نشانی')->columnSpanFull(),
                TextInput::make('plate')->label('پلاک')->maxLength(20),
                TextInput::make('unit')->label('واحد')->maxLength(20),
                Toggle::make('is_default')->label('آدرس پیش‌فرض'),
                Toggle::make('is_billing')->label('آدرس صورت‌حساب'),
            ]),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withoutGlobalScopes([SoftDeletingScope::class]))
            ->columns([
                TextColumn::make('label')->label('عنوان')->placeholder('بدون عنوان')->searchable(),
                TextColumn::make('full_address')->label('نشانی کامل')->state(fn (UserAddress $record): string => $record->full_address ?: 'نشانی ثبت نشده')
                    ->description(fn (UserAddress $record): ?string => $this->missingFields($record) ?: null)
                    ->wrap(),
                TextColumn::make('receiver_name')->label('گیرنده')->placeholder('ناقص'),
                IconColumn::make('is_default')->label('پیش‌فرض')->boolean(),
                IconColumn::make('is_billing')->label('صورت‌حساب')->boolean(),
            ])
            ->filters([TrashedFilter::make()->label('آدرس‌های حذف‌شده')])
            ->headerActions([
                CreateAction::make()->label('افزودن آدرس')->databaseTransaction()
                    ->mutateDataUsing(function (array $data): array {
                        if (($data['is_default'] ?? false) === true) {
                            $this->getOwnerRecord()->addresses()->update(['is_default' => false]);
                        }

                        $data['platform'] = $this->getOwnerRecord()->platform;

                        return $data;
                    }),
            ])
            ->recordActions([
                EditAction::make()->label('ویرایش')->databaseTransaction()
                    ->before(function (EditAction $action): void {
                        if (($action->getRawData()['is_default'] ?? false) !== true) {
                            return;
                        }

                        $this->getOwnerRecord()->addresses()
                            ->whereKeyNot($action->getRecord()->getKey())
                            ->update(['is_default' => false]);
                    }),
                DeleteAction::make()->label('حذف'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    private function missingFields(UserAddress $address): string
    {
        $missing = collect([
            'استان' => $address->province_id,
            'شهر' => $address->city_id,
            'نشانی' => $address->address_line,
            'کد پستی' => $address->postal_code,
            'تلفن گیرنده' => $address->receiver_phone,
        ])->filter(fn ($value) => blank($value))->keys();

        return $missing->isEmpty() ? '' : 'اطلاعات ناقص: '.$missing->implode('، ');
    }
}
