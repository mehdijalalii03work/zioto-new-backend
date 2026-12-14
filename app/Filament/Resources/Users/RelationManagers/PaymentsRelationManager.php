<?php

namespace App\Filament\Resources\Users\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'پرداخت‌ها';

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('order.order_number')->label('شماره سفارش')->placeholder('—'),
            TextColumn::make('gateway')->label('درگاه')->formatStateUsing(fn (?string $state): string => match ($state) {
                'sadad' => 'سداد (بانک ملی)', 'parsian' => 'پارسیان', 'zarinpal' => 'زرین‌پال', 'digipay' => 'دیجی‌پی', default => $state ?: '—',
            })->badge(),
            TextColumn::make('amount')->label('مبلغ')->numeric(decimalPlaces: 0)->suffix(' ریال'),
            TextColumn::make('status')->label('وضعیت')->badge()->formatStateUsing(fn (?string $state): string => match ($state) {
                'pending' => 'در انتظار', 'expired' => 'منقضی شده', 'awaiting_verify' => 'در انتظار تأیید', 'paid' => 'موفق', 'failed' => 'ناموفق', 'refunded' => 'مستردشده', default => $state ?: '—',
            })->color(fn (?string $state): string => $state === 'paid' ? 'success' : (in_array($state, ['failed', 'refunded'], true) ? 'danger' : (in_array($state, ['expired', 'awaiting_verify'], true) ? 'gray' : 'warning'))),
            TextColumn::make('created_at')->label('تاریخ تلاش')->jalaliDateTime('H:i Y/m/d')->sortable(),
            TextColumn::make('paid_at')->label('تاریخ پرداخت')->jalaliDateTime('H:i Y/m/d')->placeholder('—'),
        ])->defaultSort('created_at', 'desc');
    }
}
