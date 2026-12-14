<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Pages\Enums\ContentTabPosition;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Modules\Payment\Models\Payment;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    protected static ?string $title = 'مشاهده کاربر';

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('خلاصه کاربر')
                    ->icon('heroicon-o-user')
                    ->compact()
                    ->columnSpanFull()
                    ->schema([
                                Section::make('اطلاعات هویتی')
                                    ->icon('heroicon-o-user')
                                    ->compact()
                                    ->columnSpanFull()
                                    ->schema([
                                        Grid::make(4)
                                            ->schema([
                                                TextEntry::make('platform')
                                                    ->label('پلتفرم')
                                                    ->badge()
                                                    ->formatStateUsing(fn (?string $state): string => $state === 'nopay' ? 'نوپی' : ($state === 'main' ? 'زیوتو' : ($state ?: '—'))),
                                                TextEntry::make('phone_verified_at')
                                                    ->label('تأیید تلفن')
                                                    ->state(fn (User $record): string => $record->phone_verified_at ? 'تأیید شده' : 'تأیید نشده')
                                                    ->badge()
                                                    ->color(fn (User $record): string => $record->phone_verified_at ? 'success' : 'warning'),
                                                TextEntry::make('email_verified_at')
                                                    ->label('تأیید ایمیل')
                                                    ->state(fn (User $record): string => $record->email_verified_at ? 'تأیید شده' : 'تأیید نشده')
                                                    ->badge()
                                                    ->color(fn (User $record): string => $record->email_verified_at ? 'success' : 'warning'),
                                                TextEntry::make('identity_verification_status')
                                                    ->label('وضعیت احراز هویت')
                                                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                                                        'verified' => 'تأیید شده', 'pending' => 'در انتظار بررسی', 'birth_date_mismatch' => 'مغایرت تاریخ تولد', default => $state ?: 'ثبت نشده',
                                                    })->badge(),
                                                TextEntry::make('orders_count')
                                                    ->label('تعداد سفارش‌ها')
                                                    ->state(fn (User $record): int => $record->orders()->count())
                                                    ->badge(),
                                                TextEntry::make('addresses_count')
                                                    ->label('تعداد آدرس‌ها')
                                                    ->state(fn (User $record): int => $record->addresses()->count())
                                                    ->badge(),
                                                TextEntry::make('last_order_at')
                                                    ->label('آخرین سفارش')
                                                    ->state(fn (User $record) => $record->orders()->latest()->value('created_at'))
                                                    ->jalaliDateTime('H:i Y/m/d')
                                                    ->placeholder('سفارشی ثبت نشده'),
                                                TextEntry::make('created_at')
                                                    ->label('عضویت از')
                                                    ->jalaliDateTime('H:i Y/m/d'),
                                            ]),
                                        Grid::make(3)
                                            ->schema([
                                                TextEntry::make('first_name')
                                                    ->label('نام'),
                                                TextEntry::make('last_name')
                                                    ->label('نام خانوادگی'),
                                                TextEntry::make('birth_date')
                                                    ->label('تاریخ تولد')
                                                    ->jalaliDate('Y/m/d'),
                                            ]),

                                        Grid::make(3)
                                            ->schema([
                                                TextEntry::make('national_code')
                                                    ->label('کد ملی'),
                                                TextEntry::make('phone')
                                                    ->label('موبایل'),
                                                IconEntry::make('shahkar_verified')
                                                    ->label('احراز هویت شاهکار')
                                                    ->boolean(),
                                                TextEntry::make('email')
                                                    ->default('-')
                                                    ->label('ایمیل'),

                                                TextEntry::make('updated_at')
                                                    ->label('آخرین بروزرسانی')
                                                    ->jalaliDateTime('H:i Y/m/d'),
                                            ]),
                                    ])
                                    ->columnSpanFull(),
                                Section::make('نیازمند بررسی')
                                    ->icon('heroicon-o-exclamation-triangle')
                                    ->columnSpanFull()
                                    ->visible(fn (User $record): bool => $this->hasCancelledOrderWithPendingPayment($record))
                                    ->schema([
                                        TextEntry::make('payment_attention')
                                            ->hiddenLabel()
                                            ->state(fn (): string => 'برای یک سفارش لغوشده، پرداخت در انتظار ثبت شده است. برای بررسی جزئیات سفارش باز کنید.')
                                            ->icon('heroicon-o-arrow-top-right-on-square')
                                            ->color('warning')
                                            ->url(fn (User $record): ?string => $this->attentionOrderUrl($record)),
                                    ]),
                    ]),
            ]);
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return 'خلاصه';
    }

    public function getContentTabIcon(): string
    {
        return 'heroicon-o-user';
    }

    public function getContentTabPosition(): ?ContentTabPosition
    {
        return ContentTabPosition::Before;
    }

    public function getContentTabComponent(): Tab
    {
        return parent::getContentTabComponent()
            ->schema([EmbeddedSchema::make('infolist')]);
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->label('ویرایش')
                ->visible(fn (): bool => auth()->user()?->can('update', $this->record) ?? false),
            RestoreAction::make()
                ->label('بازیابی')
                ->visible(fn () => filled($this->record->deleted_at)),
            ForceDeleteAction::make()
                ->label('حذف دائمی')
                ->visible(fn () => (auth()->user()?->isAdmin() ?? false) && filled($this->record->deleted_at)),
            DeleteAction::make()
                ->label('حذف')
                ->visible(fn () => (auth()->user()?->isAdmin() ?? false) && is_null($this->record->deleted_at)),
        ];
    }

    private function hasCancelledOrderWithPendingPayment(User $user): bool
    {
        return $user->orders()
            ->where('status', 'cancelled')
            ->whereHas('payments', fn ($query) => $query->whereIn('status', ['pending', Payment::AWAITING_VERIFICATION]))
            ->exists();
    }

    private function attentionOrderUrl(User $user): ?string
    {
        $order = $user->orders()
            ->where('status', 'cancelled')
            ->whereHas('payments', fn ($query) => $query->whereIn('status', ['pending', Payment::AWAITING_VERIFICATION]))
            ->latest()
            ->first();

        return $order ? OrderResource::getUrl('view', ['record' => $order]) : null;
    }
}
