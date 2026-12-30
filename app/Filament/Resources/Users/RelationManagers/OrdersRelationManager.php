<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\Orders\OrderResource;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Modules\Order\Models\Order;

class OrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'orders';

    protected static ?string $title = 'سفارش‌ها';

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('order_number')->label('شماره سفارش')->url(fn (Order $record): string => OrderResource::getUrl('view', ['record' => $record]))->searchable(),
            TextColumn::make('created_at')->label('تاریخ')->jalaliDateTime('H:i Y/m/d')->sortable(),
            TextColumn::make('total_amount')->label('مبلغ')->numeric(decimalPlaces: 0)->suffix(' ریال'),
            TextColumn::make('platform')->label('پلتفرم')->formatStateUsing(fn (?string $state): string => $state === 'nopay' ? 'نوپی' : ($state === 'main' ? 'زیوتو' : ($state ?: '—')))->badge(),
            TextColumn::make('status')->label('وضعیت سفارش')->badge()->formatStateUsing(fn (?string $state): string => match ($state) {
                'pending' => 'در انتظار', 'confirmed' => 'تایید شده', 'processing' => 'در حال پردازش', 'completed' => 'تکمیل‌شده', 'cancelled' => 'لغو‌شده', 'shipped' => 'ارسال‌شده', default => $state ?: '—',
            })->color(fn (?string $state): string => $state === 'cancelled' ? 'danger' : ($state === 'completed' ? 'success' : 'gray')),
            TextColumn::make('payment_status')->label('وضعیت پرداخت')->badge()->formatStateUsing(fn (?string $state): string => match ($state) {
                'pending' => 'در انتظار پرداخت', 'paid' => 'پرداخت‌شده', 'failed' => 'ناموفق', 'refunded' => 'مستردشده', default => $state ?: '—',
            })->color(fn (?string $state): string => $state === 'paid' ? 'success' : ($state === 'failed' ? 'danger' : 'warning')),
        ])
            ->filters([
                SelectFilter::make('payment_status')
                    ->label('وضعیت پرداخت')
                    ->placeholder('همه')
                    ->options([
                        'pending' => 'در انتظار پرداخت',
                        'paid' => 'پرداخت‌شده',
                        'failed' => 'ناموفق',
                        'refunded' => 'مستردشده',
                    ]),
            ])
            ->recordActions([
                Action::make('viewOrder')
                    ->label('مشاهده سفارش')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Order $record): string => OrderResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
