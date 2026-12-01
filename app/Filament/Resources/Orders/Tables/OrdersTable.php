<?php

namespace App\Filament\Resources\Orders\Tables;

use App\Filament\Resources\Orders\Exports\OrderExcelExport;
use App\Models\City;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Morilog\Jalali\Jalalian;

class OrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('order_number')
                    ->label('شماره سفارش')
                    ->searchable()
                    ->sortable()
                    ->formatStateUsing(fn ($state): string => str_pad($state, 5, '0', STR_PAD_LEFT)),

                TextColumn::make('user.name')
                    ->label('مشتری')
                    ->searchable()
                    ->sortable()
                    ->state(function ($record): string {
                        if ($record->platform === 'tapsi') {
                            $customerName = data_get(json_decode($record->notes ?? '', true), 'customer_name');
                            if (filled($customerName)) {
                                return $customerName;
                            }
                        }

                        if ($record->user?->name) {
                            return $record->user->name;
                        }

                        if ($record->platform === 'tapsi') {
                            return 'مشتری تپسی';
                        }

                        return '—';
                    }),

                TextColumn::make('user.phone')
                    ->label('شماره موبایل')
                    ->state(function ($record): string {
                        if ($record->user?->phone) {
                            return $record->user->phone;
                        }

                        return '—';
                    }),

                TextColumn::make('address.receiver_name')
                    ->label('تحویل گیرنده')
                    ->state(function ($record): string {
                        $receiverName = $record->address?->receiver_name;
                        $buyerName = $record->user?->name;

                        if ($receiverName && $receiverName !== $buyerName) {
                            return $receiverName;
                        }

                        return '—';
                    }),

                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'pending' => 'warning',
                        'confirmed' => 'info',
                        'completed' => 'success',
                        'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'pending' => 'در انتظار بررسی',
                        'confirmed' => 'تایید شده',
                        'completed' => 'تکمیل شده',
                        'cancelled' => 'لغو شده',
                        default => $state,
                    }),

                TextColumn::make('total_amount')
                    ->label('مبلغ کل (ریال)')
                    ->numeric()
                    ->sortable()
                    ->formatStateUsing(fn ($state): string => number_format($state)),

                TextColumn::make('payment_status')
                    ->label('وضعیت پرداخت')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'paid' => 'success',
                        'pending' => 'warning',
                        'failed' => 'danger',
                        'refunded' => 'gray',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'pending' => 'در انتظار پرداخت',
                        'paid' => 'پرداخت شده',
                        'failed' => 'ناموفق',
                        'refunded' => 'مسترد شده',
                        default => $state,
                    }),

                TextColumn::make('platform')
                    ->label('پلتفرم')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'main' => 'info',
                        'nopay' => 'success',
                        'tapsi' => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'main' => 'زیوتو',
                        'nopay' => 'نوپی',
                        'tapsi' => 'تپسی شاپ',
                        default => $state ?? '—',
                    })
                    ->toggleable(),

                TextColumn::make('payments.gateway')
                    ->label('درگاه')
                    ->badge()
                    ->color(fn ($state): string => match ($state) {
                        'parsian' => 'info',
                        'digipay' => 'primary',
                        'kamanlend' => 'warning',
                        'smartis' => 'success',
                        'nopay' => 'danger',
                        default => 'gray',
                    })
                    ->state(function ($record): ?string {
                        if ($record->platform === 'tapsi') {
                            return 'tapsi';
                        }

                        return $record->payments->first()?->gateway;
                    })
                    ->formatStateUsing(fn ($state): string => match ($state) {
                        'parsian' => 'پارسیان',
                        'digipay' => 'دیجی‌پی',
                        'kamanlend' => 'کمان‌لند',
                        'smartis' => ' اسمارتیز',
                        'nopay' => 'نوپی',
                        'tapsi' => 'تپسی شاپ',
                        default => $state ?? '—',
                    }),

                TextColumn::make('shipping.shipping_method_name')
                    ->label('روش ارسال')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('shipping.tracking_number')
                    ->label('رهگیری')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->formatStateUsing(fn ($state) => $state ?: '—'),

                TextColumn::make('hesabfa_invoice_number')
                    ->label('حسابفا')
                    ->badge()
                    ->color(fn ($state) => $state ? 'success' : 'gray')
                    ->formatStateUsing(fn ($state) => $state ? "فاکتور #{$state}" : 'ارسال نشده')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('tapsi_order_id')
                    ->label('شناسه تپسی')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->formatStateUsing(fn ($state) => $state ?: '—'),

                TextColumn::make('tapsi_shipment_bundle')
                    ->label('مرسوله تپسی')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->formatStateUsing(fn ($state) => $state ?: '—'),

                TextColumn::make('tapsi_delivery_method')
                    ->label('روش ارسال تپسی')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'vendor' => 'info',
                        'platform' => 'primary',
                        'pickup' => 'success',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'vendor' => 'فروشنده',
                        'platform' => 'پلتفرم',
                        'pickup' => 'حضوری',
                        default => '—',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('تاریخ ثبت')
                    ->dateTime()
                    ->jalaliDateTime('H:i Y/m/d')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('city')
                    ->label('شهر')
                    ->placeholder('همه شهرها')
                    ->searchable()
                    ->options(fn (): array => City::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        $city = City::query()->find($data['value']);

                        if (! $city) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->where(function (Builder $orders) use ($city): void {
                            $orders
                                ->whereHas('address', fn (Builder $address): Builder => $address->where('city_id', $city->id))
                                ->orWhere('shipping_address_snapshot->city', $city->name);
                        });
                    }),
                Filter::make('created_at')
                    ->label('تاریخ ثبت')
                    ->schema([
                        DatePicker::make('from')
                            ->label('از تاریخ')
                            ->jalali()
                            ->native(false)
                            ->displayFormat('Y/m/d')
                            ->placeholder('۱۴۰۳/۰۱/۰۱'),
                        DatePicker::make('until')
                            ->label('تا تاریخ')
                            ->jalali()
                            ->native(false)
                            ->displayFormat('Y/m/d')
                            ->placeholder('۱۴۰۳/۱۲/۲۹'),
                    ])
                    ->columns(2)
                    ->query(function (Builder $query, array $data): Builder {
                        $from = self::parseFilterDate($data['from'] ?? null)?->startOfDay();
                        $until = self::parseFilterDate($data['until'] ?? null)?->endOfDay();

                        return $query
                            ->when($from && $until, fn (Builder $q): Builder => $q->whereBetween('created_at', [$from, $until]))
                            ->when($from && ! $until, fn (Builder $q): Builder => $q->where('created_at', '>=', $from))
                            ->when(! $from && $until, fn (Builder $q): Builder => $q->where('created_at', '<=', $until));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null) && ($from = self::parseFilterDate($data['from']))) {
                            $indicators[] = 'از '.Jalalian::fromCarbon($from)->format('Y/m/d');
                        }

                        if (filled($data['until'] ?? null) && ($until = self::parseFilterDate($data['until']))) {
                            $indicators[] = 'تا '.Jalalian::fromCarbon($until)->format('Y/m/d');
                        }

                        return $indicators;
                    }),
                Filter::make('total_amount')
                    ->label('مبلغ سفارش (ریال)')
                    ->schema([
                        TextInput::make('min')
                            ->label('حداقل مبلغ')
                            ->numeric()
                            ->minValue(0),
                        TextInput::make('max')
                            ->label('حداکثر مبلغ')
                            ->numeric()
                            ->minValue(0),
                    ])
                    ->columns(2)
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(filled($data['min'] ?? null), fn (Builder $orders): Builder => $orders->where('total_amount', '>=', $data['min']))
                            ->when(filled($data['max'] ?? null), fn (Builder $orders): Builder => $orders->where('total_amount', '<=', $data['max']));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['min'] ?? null)) {
                            $indicators[] = 'از '.number_format((int) $data['min']).' ریال';
                        }

                        if (filled($data['max'] ?? null)) {
                            $indicators[] = 'تا '.number_format((int) $data['max']).' ریال';
                        }

                        return $indicators;
                    }),
                SelectFilter::make('platform')
                    ->label('پلتفرم')
                    ->placeholder('همه')
                    ->options([
                        'main' => 'زیوتو',
                        'nopay' => 'نوپی',
                        'tapsi' => 'تپسی شاپ',
                    ]),
                SelectFilter::make('gateway')
                    ->label('درگاه پرداخت')
                    ->placeholder('همه')
                    ->options([
                        'parsian' => 'پارسیان',
                        'digipay' => 'دیجی‌پی',
                        'kamanlend' => 'کمان‌لند',
                        'smartis' => 'اسمارتیز',
                        'nopay' => 'نوپی',
                    ])
                    ->query(function ($query, array $data) {
                        if (blank($data['value'])) {
                            return $query;
                        }

                        return $query->whereHas('payments', fn ($q) => $q->where('gateway', $data['value']));
                    }),
                SelectFilter::make('tapsi_orders')
                    ->label('فقط سفارشات تپسی')
                    ->placeholder('همه')
                    ->options([
                        'pending' => 'تپسی - در انتظار بررسی',
                        'all' => 'همه سفارشات تپسی',
                    ])
                    ->query(function ($query, array $data) {
                        if (blank($data['value'])) {
                            return $query;
                        }

                        if ($data['value'] === 'pending') {
                            return $query->where('platform', 'tapsi')->where('status', 'pending');
                        }

                        return $query->where('platform', 'tapsi');
                    }),
                TrashedFilter::make(),
            ])
            ->defaultPaginationPageOption(25)
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make()
                    ->label('مشاهده'),

                EditAction::make()
                    ->label('ویرایش'),

                RestoreAction::make()
                    ->label('بازیابی'),

                ForceDeleteAction::make()
                    ->label('حذف دائمی'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('export_excel')
                        ->label('دانلود خروجی اکسل')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->authorize('order.view')
                        ->action(fn ($records) => app(OrderExcelExport::class)->export($records))
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('change_status')
                        ->label('تغییر وضعیت')
                        ->icon('heroicon-o-arrow-path')
                        ->authorize('order.edit')
                        ->modalHeading('تغییر وضعیت سفارش‌ها')
                        ->modalDescription('وضعیت جدید را برای سفارش‌های انتخاب شده مشخص کنید.')
                        ->form([
                            Select::make('status')
                                ->label('وضعیت جدید')
                                ->options([
                                    'pending' => 'در انتظار بررسی',
                                    'confirmed' => 'تایید شده',
                                    'completed' => 'تکمیل شده',
                                    'cancelled' => 'لغو شده',
                                ])
                                ->required(),
                        ])
                        ->action(function ($records, array $data) {
                            $records->each(fn ($record) => $record->update(['status' => $data['status']]));

                            Notification::make()
                                ->title('وضعیت سفارش‌ها با موفقیت تغییر یافت')
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion()
                        ->requiresConfirmation(),

                    DeleteBulkAction::make()
                        ->label('حذف انتخاب شده‌ها'),

                    RestoreBulkAction::make()
                        ->label('بازیابی انتخاب شده‌ها'),

                    ForceDeleteBulkAction::make()
                        ->label('حذف دائمی انتخاب شده‌ها'),
                ]),
            ]);
    }

    /**
     * DatePicker با ->jalali() معمولاً میلادی (Y-m-d) برمی‌گرداند،
     * ولی برای اطمینان ورودی شمسی (Y/m/d) هم پشتیبانی می‌شود.
     */
    public static function parseFilterDate(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            if (is_string($value) && str_contains($value, '/')) {
                $year = (int) explode('/', $value)[0];

                if ($year < 1700) {
                    // toCarbon() از Carbon\Carbon برمی‌گرداند؛ برای هماهنگی با تایپ متد نرمالایز می‌کنیم.
                    return Carbon::parse(Jalalian::fromFormat('Y/m/d', $value)->toCarbon()->toDateTimeString());
                }
            }

            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
