<?php

namespace App\Filament\Resources\Orders\Tables;

use App\Enums\Permission;
use App\Filament\Resources\Orders\Exports\OrderExcelExport;
use App\Models\City;
use App\Services\RahkaranInvoiceService;
use Filament\Actions\ActionGroup;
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
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('rahkaranInvoices'))
            ->columns([
                TextColumn::make('row_index')
                    ->label('ردیف')
                    ->rowIndex(),

                TextColumn::make('payment_gateway_status')
                    ->label('درگاه / وضعیت')
                    ->badge()
                    ->listWithLineBreaks()
                    ->color(fn (string $state): string => match ($state) {
                        'پرداخت شده' => 'success',
                        'در انتظار پرداخت' => 'warning',
                        'ناموفق' => 'danger',
                        'مسترد شده' => 'gray',
                        default => 'primary',
                    })
                    ->state(function ($record): array {
                        $gateway = $record->platform === 'tapsi' ? 'tapsi' : $record->payments->first()?->gateway;
                        $gatewayLabel = match ($gateway) {
                            'parsian' => 'پارسیان',
                            'sadad' => 'سداد (بانک ملی)',
                            'digipay' => 'دیجی‌پی',
                            'kamanlend' => 'کمان‌لند',
                            'smartis' => 'اسمارتیز',
                            'nopay' => 'نوپی',
                            'tapsi' => 'تپسی شاپ',
                            default => '—',
                        };
                        $statusLabel = match ($record->payment_status) {
                            'pending' => 'در انتظار پرداخت',
                            'paid' => 'پرداخت شده',
                            'failed' => 'ناموفق',
                            'refunded' => 'مسترد شده',
                            default => $record->payment_status ?? '—',
                        };

                        return [$gatewayLabel, $statusLabel];
                    }),

                TextColumn::make('created_at')
                    ->label('تاریخ و ساعت')
                    ->dateTime()
                    ->jalaliDateTime('H:i Y/m/d')
                    ->sortable(),

                TextColumn::make('order_number')
                    ->label('شماره فاکتور')
                    ->searchable()
                    ->sortable()
                    ->formatStateUsing(fn ($state): string => str_pad($state, 5, '0', STR_PAD_LEFT)),

                TextColumn::make('hesabfa_invoice_number')
                    ->label('فاکتور حسابفا')
                    ->state(fn ($record): string => filled($record->hesabfa_invoice_number)
                        ? (string) $record->hesabfa_invoice_number
                        : '—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('rahkaran_invoice_numbers')
                    ->label('فاکتور راهکاران')
                    ->badge()
                    ->color(fn (string $state): string => $state === '—' ? 'gray' : 'primary')
                    ->state(function ($record): array {
                        $invoiceNumbers = $record->rahkaranInvoices
                            ->pluck('remote_id')
                            ->filter(fn ($invoiceNumber): bool => filled($invoiceNumber))
                            ->map(fn ($invoiceNumber): string => (string) $invoiceNumber)
                            ->values()
                            ->all();

                        if ($invoiceNumbers === [] && filled($record->rahkaran_invoice_id)) {
                            $invoiceNumbers[] = (string) $record->rahkaran_invoice_id;
                        }

                        return $invoiceNumbers ?: ['—'];
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('tapsi_order_number')
                    ->label('شماره سفارش تپسی‌شاپ')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('paid_amount')
                    ->label('مبلغ پرداخت شده')
                    ->state(function ($record): int {
                        $paidAmount = (int) $record->payments->whereNotNull('paid_at')->sum('amount');
                        if ($paidAmount > 0) {
                            return $paidAmount;
                        }

                        return $record->platform === 'tapsi' && $record->payment_status === 'paid'
                            ? (int) $record->total_amount
                            : $paidAmount;
                    })
                    ->formatStateUsing(fn ($state): string => number_format((int) $state)),

                TextColumn::make('user.name')
                    ->label('نام مشتری')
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

                        return $record->platform === 'tapsi' ? 'مشتری تپسی' : '—';
                    }),

                TextColumn::make('user.phone')
                    ->label('موبایل')
                    ->state(fn ($record): string => $record->user?->phone ?? '—'),

                TextColumn::make('national_code')
                    ->label('کد ملی')
                    ->state(fn ($record): string => $record->user?->national_code ?? $record->address?->receiver_national_code ?? '—'),

                TextColumn::make('order_number')
                    ->label('کد پیگیری')
                    ->searchable()
                    ->formatStateUsing(fn ($state): string => str_pad($state, 5, '0', STR_PAD_LEFT)),

                TextColumn::make('items_summary')
                    ->label('اقلام خریداری شده')
                    ->badge()
                    ->color('success')
                    ->state(fn ($record): array => $record->items
                        ->groupBy('product_name')
                        ->map(fn ($items, $productName): string => "{$productName} ({$items->sum('quantity')})")
                        ->values()
                        ->all() ?: ['—'])
                    ->width('18rem')
                    ->wrap(),

                TextColumn::make('shipping.shipping_method_name')
                    ->label('روش ارسال')
                    ->formatStateUsing(fn ($state): string => $state ?: '—'),
            ])
            ->filters([
                Filter::make('payment_reconciliation')
                    ->label('نیازمند تطبیق مالی')
                    ->query(self::requiringPaymentReconciliation(...)),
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
                        TextInput::make('starts_with')
                            ->label('شروع مبلغ با')
                            ->numeric()
                            ->minValue(0),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $prefix = $data['starts_with'] ?? null;

                        return filled($prefix)
                            ? $query->whereRaw('CAST(total_amount AS CHAR) LIKE ?', [$prefix.'%'])
                            : $query;
                    })
                    ->indicateUsing(function (array $data): array {
                        return filled($data['starts_with'] ?? null)
                            ? ['شروع مبلغ با '.number_format((int) $data['starts_with']).' ریال']
                            : [];
                    }),
                SelectFilter::make('platform')
                    ->label('پلتفرم')
                    ->placeholder('همه')
                    ->options([
                        'main' => 'زیوتو',
                        'nopay' => 'نوپی',
                        'tapsi' => 'تپسی شاپ',
                    ]),
                SelectFilter::make('rahkaran_invoice_status')
                    ->label('وضعیت فاکتور راهکاران')
                    ->placeholder('همه وضعیت‌ها')
                    ->options([
                        'registered' => 'ثبت‌شده',
                        'error' => 'دارای خطا',
                        'unregistered' => 'ثبت‌نشده',
                        'no_request' => 'بدون سابقهٔ ارسال',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'registered' => $query->where(function (Builder $orders): void {
                                $orders
                                    ->where('rahkaran_sync_status', 'success')
                                    ->orWhereNotNull('rahkaran_invoice_id')
                                    ->orWhereHas('rahkaranInvoices', fn (Builder $invoices): Builder => $invoices->whereNotNull('remote_id'));
                            }),
                            'error' => $query
                                ->whereNull('rahkaran_invoice_id')
                                ->whereDoesntHave('rahkaranInvoices', fn (Builder $invoices): Builder => $invoices->whereNotNull('remote_id'))
                                ->where(function (Builder $orders): void {
                                    $orders
                                        ->where('rahkaran_sync_status', 'failed')
                                        ->orWhereNotNull('rahkaran_sync_error')
                                        ->orWhereHas('rahkaranInvoices', fn (Builder $invoices): Builder => $invoices
                                            ->whereNotNull('last_error')
                                            ->orWhereIn('status', ['failed', 'reconciliation'])
                                            ->orWhereIn('serial_status', ['failed', 'reconciliation']));
                                }),
                            'unregistered' => $query
                                ->whereNull('rahkaran_invoice_id')
                                ->where(fn (Builder $orders): Builder => $orders
                                    ->whereNull('rahkaran_sync_status')
                                    ->orWhere('rahkaran_sync_status', '!=', 'success'))
                                ->whereNull('rahkaran_sync_error')
                                ->whereDoesntHave('rahkaranInvoices', fn (Builder $invoices): Builder => $invoices
                                    ->whereNotNull('remote_id')
                                    ->orWhereNotNull('last_error')
                                    ->orWhereIn('status', ['failed', 'reconciliation'])
                                    ->orWhereIn('serial_status', ['failed', 'reconciliation']))
                                ->where(function (Builder $orders): void {
                                    $orders
                                        ->whereNotNull('rahkaran_sync_status')
                                        ->orWhereHas('rahkaranInvoices');
                                }),
                            'no_request' => $query
                                ->whereNull('rahkaran_sync_status')
                                ->whereNull('rahkaran_sync_error')
                                ->whereNull('rahkaran_invoice_id')
                                ->whereDoesntHave('rahkaranInvoices'),
                            default => $query,
                        };
                    }),
                SelectFilter::make('gateway')
                    ->label('درگاه پرداخت')
                    ->placeholder('همه')
                    ->options([
                        'parsian' => 'پارسیان',
                        'sadad' => 'سداد (بانک ملی)',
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
            ->paginationPageOptions([25, 50, 100, 200])
            ->defaultPaginationPageOption(25)
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()
                        ->label('مشاهده'),

                    EditAction::make()
                        ->label('ویرایش'),

                    RestoreAction::make()
                        ->label('بازیابی'),

                    ForceDeleteAction::make()
                        ->label('حذف دائمی'),
                ]),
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

                    BulkAction::make('sync_to_rahkaran')
                        ->label('ارسال به راهکاران')
                        ->icon('heroicon-o-arrow-up-tray')
                        ->color('info')
                        ->authorize(Permission::HesabfaSync->value)
                        ->visible(fn (): bool => (bool) setting('send_invoices_to_rahkaran', false))
                        ->modalHeading('ارسال سفارش‌ها به راهکاران')
                        ->modalDescription('ارسال مجدد سفارش‌هایی که قبلاً در راهکاران ثبت شده‌اند ممکن است فاکتور تکراری بسازد. پیش از تأیید، وضعیت فاکتورها را در راهکاران بررسی کنید.')
                        ->requiresConfirmation()
                        ->action(function ($records): void {
                            $succeeded = 0;
                            $failed = [];
                            $invoices = app(RahkaranInvoiceService::class);

                            foreach ($records as $record) {
                                $result = $invoices->syncOrder($record, force: true);

                                if ($result['success']) {
                                    $succeeded++;
                                } else {
                                    $failed[] = '#'.str_pad((string) $record->order_number, 5, '0', STR_PAD_LEFT).': '.$result['message'];
                                }
                            }

                            $notification = Notification::make()
                                ->title("{$succeeded} سفارش با موفقیت به راهکاران ارسال شد")
                                ->body($failed === [] ? null : implode("\n", $failed));

                            if ($failed === []) {
                                $notification->success();
                            } else {
                                $notification->warning();
                            }

                            $notification->send();
                        })
                        ->deselectRecordsAfterCompletion(),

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
    public static function requiringPaymentReconciliation(Builder $query): Builder
    {
        return $query->where(function (Builder $orders): void {
            $orders
                ->whereHas('orderNotes', fn (Builder $notes): Builder => $notes
                    ->where('type', 'payment')
                    ->where(fn (Builder $messages): Builder => $messages
                        ->where('note', 'like', 'نتیجهٔ پرداخت مشخص نشد و نیازمند تطبیق مالی است.%')
                        ->orWhere('note', 'like', 'پرداخت تأیید شد اما سفارش قابل تأیید نیست. بررسی مالی و برگشت وجه%')
                        ->orWhere('note', 'like', 'پرداخت موفق نیازمند تطبیق مالی است%')))
                ->orWhereHas('payments', fn (Builder $payments): Builder => $payments
                    ->where('status', 'awaiting_verify'));
        });
    }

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
