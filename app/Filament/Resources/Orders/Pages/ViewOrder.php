<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\Permission;
use App\Filament\Resources\Orders\OrderResource;
use App\Observers\HesabfaObserver;
use App\Services\RahkaranInvoiceService;
use App\Support\Platform;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected static ?string $title = 'مشاهده سفارش';

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(4)
                    ->columnSpanFull()
                    ->schema([
                        // ==========================================
                        // بخش اصلی (ستون سمت چپ - ۳ ستون از ۴)
                        // ==========================================
                        Section::make('اطلاعات سفارش')
                            ->icon('heroicon-o-shopping-cart')
                            ->columnSpan(3)
                            ->schema([
                                // ---------- اطلاعات پایه ----------
                                Fieldset::make('اطلاعات پایه')
                                    ->schema([
                                        Grid::make(5)
                                            ->schema([
                                                TextEntry::make('order_number')
                                                    ->label('شماره سفارش')
                                                    ->badge(),

                                                TextEntry::make('user.name')
                                                    ->label('مشتری')
                                                    ->placeholder('—')
                                                    ->state(function ($record): ?string {
                                                        if ($record->user?->name) {
                                                            return $record->user->name;
                                                        }

                                                        return null;
                                                    }),

                                                TextEntry::make('status')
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

                                                TextEntry::make('created_at')
                                                    ->label('تاریخ ثبت')
                                                    ->dateTime()
                                                    ->jalaliDateTime('H:i Y/m/d'),

                                                TextEntry::make('updated_at')
                                                    ->label('آخرین بروزرسانی')
                                                    ->dateTime('Y/m/d H:i')
                                                    ->jalaliDateTime('H:i Y/m/d'),
                                            ])->columnSpanFull(),
                                    ]),

                                // ---------- اطلاعات مالی ----------
                                Fieldset::make('اطلاعات مالی')
                                    ->schema([
                                        Grid::make(3)
                                            ->schema([
                                                TextEntry::make('payments.gateway')
                                                    ->label('درگاه پرداخت')
                                                    ->placeholder('—')
                                                    ->badge()
                                                    ->color(fn ($state): string => match ($state) {
                                                        'parsian' => 'info',
                                                        'digipay' => 'primary',
                                                        'kamanlend' => 'warning',
                                                        'smartis' => 'success',
                                                        'nopay' => 'danger',
                                                        default => 'gray',
                                                    })
                                                    ->formatStateUsing(fn ($state): string => match ($state) {
                                                        'parsian' => 'پارسیان',
                                                        'digipay' => 'دیجی‌پی',
                                                        'kamanlend' => 'کمان‌لند',
                                                        'smartis' => 'اسمارتیز',
                                                        'nopay' => 'نوپی',
                                                        default => $state ?? '—',
                                                    }),

                                                TextEntry::make('payment_status')
                                                    ->label('وضعیت پرداخت')
                                                    ->badge()
                                                    ->color(fn (string $state): string => match ($state) {
                                                        'paid' => 'success',
                                                        'failed' => 'danger',
                                                        'refunded' => 'warning',
                                                        default => 'gray',
                                                    })
                                                    ->formatStateUsing(fn (string $state): string => match ($state) {
                                                        'pending' => 'در انتظار پرداخت',
                                                        'paid' => 'پرداخت شده',
                                                        'failed' => 'ناموفق',
                                                        'refunded' => 'مسترد شده',
                                                        default => $state,
                                                    }),

                                                TextEntry::make('total_amount')
                                                    ->label('مبلغ کل')
                                                    ->formatStateUsing(fn ($state): string => number_format($state).' ریال'),

                                                TextEntry::make('items_subtotal')
                                                    ->label('مجموع مبلغ اقلام')
                                                    ->state(fn ($record): string => number_format($record->items->sum('subtotal')))
                                                    ->formatStateUsing(fn ($state): string => $state.' ریال'),

                                                TextEntry::make('shipping.shipping_cost')
                                                    ->label('هزینه ارسال')
                                                    ->formatStateUsing(fn ($state): string => $state ? number_format($state).' ریال' : '0')
                                                    ->placeholder('-'),

                                                TextEntry::make('installment_fee')
                                                    ->label('کارمزد اقساط')
                                                    ->state(fn ($record): ?string => data_get(json_decode($record->notes, true), 'installment_fee'))
                                                    ->formatStateUsing(fn ($state): string => $state ? number_format($state).' ریال' : '—')
                                                    ->placeholder('—'),

                                                TextEntry::make('discount_status')
                                                    ->label('وضعیت تخفیف')
                                                    ->state(fn ($record): string => (int) $record->discount_amount > 0 ? 'تخفیف اعمال شده' : 'تخفیفی اعمال نشده')
                                                    ->badge()
                                                    ->color(fn ($record): string => (int) $record->discount_amount > 0 ? 'success' : 'gray'),

                                                TextEntry::make('discount_code_snapshot')
                                                    ->label('کد تخفیف')
                                                    ->placeholder('—'),

                                                TextEntry::make('discount_amount')
                                                    ->label('مبلغ تخفیف')
                                                    ->formatStateUsing(fn ($state): string => (int) $state > 0 ? number_format((int) $state).' ریال' : '—'),
                                            ])->columnSpanFull(),
                                    ]),

                                // ---------- اطلاعات گیرنده و آدرس ----------
                                Fieldset::make('اطلاعات گیرنده و آدرس')
                                    ->schema([
                                        Grid::make(4)
                                            ->schema([
                                                TextEntry::make('deliverTo')
                                                    ->label('تحویل به')
                                                    ->state(function ($record): string {
                                                        $receiverName = $record->address?->receiver_name ?? data_get($record->shipping_address_snapshot, 'full_name');

                                                        return filled($receiverName) && $receiverName !== $record->user?->name ? 'شخص دیگر' : 'خریدار';
                                                    })
                                                    ->badge()
                                                    ->color(function ($record): string {
                                                        $receiverName = $record->address?->receiver_name ?? data_get($record->shipping_address_snapshot, 'full_name');

                                                        return filled($receiverName) && $receiverName !== $record->user?->name ? 'warning' : 'success';
                                                    }),

                                                TextEntry::make('shipping.shippingMethod.name')
                                                    ->label('روش ارسال')
                                                    ->placeholder('—'),

                                                TextEntry::make('address.receiver_name')
                                                    ->label('نام گیرنده')
                                                    ->placeholder('—')
                                                    ->state(fn ($record): ?string => $record->address?->receiver_name ?? data_get($record->shipping_address_snapshot, 'full_name'))
                                                    ->visible(function ($record): bool {
                                                        $receiverName = $record->address?->receiver_name ?? data_get($record->shipping_address_snapshot, 'full_name');

                                                        return filled($receiverName) && $receiverName !== $record->user?->name;
                                                    }),

                                                TextEntry::make('address.receiver_phone')
                                                    ->label('تلفن گیرنده')
                                                    ->placeholder('—')
                                                    ->state(fn ($record): ?string => $record->address?->receiver_phone ?? data_get($record->shipping_address_snapshot, 'phone'))
                                                    ->visible(function ($record): bool {
                                                        $receiverName = $record->address?->receiver_name ?? data_get($record->shipping_address_snapshot, 'full_name');

                                                        return filled($receiverName) && $receiverName !== $record->user?->name;
                                                    }),

                                                TextEntry::make('address.province.name')
                                                    ->label('استان')
                                                    ->placeholder('—')
                                                    ->state(fn ($record): ?string => $record->address?->province?->name ?? data_get($record->shipping_address_snapshot, 'province')),

                                                TextEntry::make('address.postal_code')
                                                    ->label('کد پستی')
                                                    ->placeholder('—')
                                                    ->state(fn ($record): ?string => $record->address?->postal_code ?? data_get($record->shipping_address_snapshot, 'postal_code')),

                                                TextEntry::make('address.receiver_national_code')
                                                    ->label('کد ملی')
                                                    ->placeholder('—')
                                                    ->state(fn ($record): ?string => $record->address?->receiver_national_code ?? data_get($record->notes, 'customer_national_code'))
                                                    ->visible(function ($record): bool {
                                                        $receiverName = $record->address?->receiver_name ?? data_get($record->shipping_address_snapshot, 'full_name');

                                                        return filled($receiverName) && $receiverName !== $record->user?->name;
                                                    }),

                                            ])->columnSpanFull(),

                                        TextEntry::make('address.full_address')
                                            ->label('آدرس کامل')
                                            ->placeholder('—')
                                            ->state(fn ($record): ?string => $record->address?->full_address ?? data_get($record->shipping_address_snapshot, 'address'))
                                            ->columnSpanFull(),

                                    ])->columnSpanFull(),

                                // ---------- اقلام سفارش ----------
                                Fieldset::make('اقلام سفارش')
                                    ->schema([
                                        RepeatableEntry::make('items')
                                            ->label('')
                                            ->schema([
                                                Grid::make(4)
                                                    ->schema([
                                                        TextEntry::make('product_name')
                                                            ->label('نام محصول'),

                                                        TextEntry::make('product_price')
                                                            ->label('قیمت واحد')
                                                            ->formatStateUsing(fn ($state): string => number_format($state).' ریال'),

                                                        TextEntry::make('quantity')
                                                            ->label('تعداد'),

                                                        TextEntry::make('subtotal')
                                                            ->label('قیمت کل')
                                                            ->formatStateUsing(fn ($state): string => number_format($state).' ریال'),
                                                    ]),
                                                RepeatableEntry::make('rahkaranSerials')
                                                    ->label('سریال‌های تخصیص‌یافته')
                                                    ->schema([
                                                        TextEntry::make('serial')->label('سریال'),
                                                    ])
                                                    ->columns(1),
                                                Grid::make(6)
                                                    ->visible(fn ($entry): bool => $entry?->getState() ? filled($entry->getState()['price_board_item'] ?? null) : false)
                                                    ->schema([
                                                        TextEntry::make('price_board_item')
                                                            ->label('آیتم تابلو قیمت')
                                                            ->formatStateUsing(fn ($state): string => match ($state) {
                                                                'Gold750_Sell' => 'طلای ۷۵۰ (فروش)',
                                                                'Gold750_Buy' => 'طلای ۷۵۰ (خرید)',
                                                                'Gold995_Sell' => 'طلای ۹۹۵ (فروش)',
                                                                'Gold995_Buy' => 'طلای ۹۹۵ (خرید)',
                                                                'Gold9999_Sell' => 'طلای ۹۹۹.۹ (فروش)',
                                                                'Gold9999_Buy' => 'طلای ۹۹۹.۹ (خرید)',
                                                                'Silver9999_Sell' => 'نقره ۹۹۹.۹ (فروش)',
                                                                'Silver9999_Buy' => 'نقره ۹۹۹.۹ (خرید)',
                                                                default => $state,
                                                            }),

                                                        TextEntry::make('board_price')
                                                            ->label('قیمت تابلو (تومان/گرم)')
                                                            ->formatStateUsing(fn ($state): string => $state ? number_format($state, 2).' تومان' : '—'),

                                                        TextEntry::make('weight')
                                                            ->label('وزن (گرم)')
                                                            ->formatStateUsing(fn ($state): string => $state ? number_format($state, 2) : '—'),

                                                        TextEntry::make('labor_coefficient')
                                                            ->label('ضریب اجرت')
                                                            ->formatStateUsing(fn ($state): string => $state ? (number_format($state * 100, 4).'٪') : '—'),

                                                        TextEntry::make('labor_cost')
                                                            ->label('مبلغ اجرت (تومان)')
                                                            ->formatStateUsing(fn ($state): string => $state ? number_format($state, 2).' تومان' : '—'),

                                                        TextEntry::make('final_price')
                                                            ->label('قیمت نهایی واحد (تومان)')
                                                            ->formatStateUsing(fn ($state): string => $state ? number_format($state, 2).' تومان' : '—'),
                                                    ]),
                                                Grid::make(1)
                                                    ->visible(fn ($entry): bool => $entry?->getState() ? filled($entry->getState()['taxes'] ?? null) : false)
                                                    ->schema([
                                                        TextEntry::make('taxes')
                                                            ->label('ماليیات‌ها')
                                                            ->formatStateUsing(function ($state): HtmlString {
                                                                if (! is_array($state) || empty($state)) {
                                                                    return new HtmlString('<span class="text-muted-foreground">—</span>');
                                                                }
                                                                $lines = [];
                                                                foreach ($state as $tax) {
                                                                    $scope = $tax['scope'] === 'labor' ? 'اجرت' : 'روی کل';
                                                                    $lines[] = "مالیات {$scope} ({$tax['rate']}٪): ".number_format($tax['amount']).' تومان';
                                                                }

                                                                return new HtmlString(implode('<br>', $lines));
                                                            }),
                                                    ]),
                                            ])
                                            ->columnSpanFull(),
                                    ]),
                            ]),

                        Section::make('وضعیت راهکاران')
                            ->icon('heroicon-o-building-library')
                            ->columnSpan(3)
                            ->visible(fn ($record): bool => filled($record->rahkaran_sync_status) || filled($record->rahkaran_invoice_id))
                            ->schema([
                                Grid::make(3)->schema([
                                    TextEntry::make('rahkaran_sync_status')->label('وضعیت ارسال'),
                                    TextEntry::make('rahkaran_invoice_id')->label('شناسه فاکتور قبلی راهکاران')
                                        ->visible(fn ($record): bool => filled($record->rahkaran_invoice_id)),
                                    TextEntry::make('rahkaran_sync_error')->label('خطای آخر')->columnSpanFull(),
                                ]),
                                RepeatableEntry::make('rahkaranInvoices')
                                    ->label('فاکتورهای راهکاران')
                                    ->columns(4)
                                    ->schema([
                                        TextEntry::make('sales_area_id')->label('شناسه حوزه فروش'),
                                        TextEntry::make('remote_id')->label('شناسه فاکتور')->placeholder('در انتظار ثبت'),
                                        TextEntry::make('status')->label('وضعیت ثبت'),
                                        TextEntry::make('serial_status')->label('وضعیت سریال‌ها'),
                                        TextEntry::make('last_error')->label('خطای آخر')->columnSpanFull(),
                                    ]),
                            ]),

                        // ==========================================
                        // سایدبار (ستون سمت راست - ۱ ستون از ۴)
                        // ==========================================
                        Section::make('یادداشت‌ها')
                            ->icon('heroicon-o-document-text')
                            ->columnSpan(1)
                            ->schema([
                                TextEntry::make('notes')
                                    ->label('یادداشت‌ها')
                                    ->formatStateUsing(function ($state): HtmlString {
                                        if (! $state) {
                                            return new HtmlString('<span class="text-muted-foreground">—</span>');
                                        }

                                        $data = json_decode($state, true);
                                        if (! is_array($data)) {
                                            return new HtmlString('<span class="text-muted-foreground">'.e($state).'</span>');
                                        }

                                        $items = [];
                                        if (isset($data['name'])) {
                                            $items[] = '<strong>نام:</strong> '.e($data['name']);
                                        }
                                        if (isset($data['phone'])) {
                                            $items[] = '<strong>تلفن:</strong> '.e($data['phone']);
                                        }
                                        if (isset($data['national_code'])) {
                                            $items[] = '<strong>کد ملی:</strong> '.e($data['national_code']);
                                        }
                                        // if (isset($data['installment_fee'])) {
                                        //     $items[] = '<strong>کارمزد اقساط:</strong> ' . number_format($data['installment_fee']) . ' ریال';
                                        // }

                                        return new HtmlString(implode('<br>', $items) ?: '<span class="text-muted-foreground">—</span>');
                                    }),

                                Grid::make(1)
                                    ->schema([
                                        TextEntry::make('hesabfa_contact_code')
                                            ->label('کد مشتری حسابفا')
                                            ->placeholder('—'),

                                        TextEntry::make('hesabfa_invoice_number')
                                            ->label('شماره فاکتور حسابفا')
                                            ->placeholder('—'),

                                        TextEntry::make('hesabfa_synced_at')
                                            ->label('تاریخ همگام‌سازی حسابفا')
                                            ->placeholder('—'),
                                    ]),

                                Grid::make(1)
                                    ->visible(fn ($record): bool => $record->platform === Platform::TAPSI)
                                    ->schema([
                                        TextEntry::make('tapsi_order_id')
                                            ->label('شناسه سفارش تپسی')
                                            ->placeholder('—'),

                                        TextEntry::make('tapsi_order_number')
                                            ->label('شماره سفارش تپسی')
                                            ->placeholder('—'),

                                        TextEntry::make('tapsi_shipment_bundle')
                                            ->label('شماره مرسوله')
                                            ->placeholder('—'),

                                        TextEntry::make('tapsi_delivery_method')
                                            ->label('روش ارسال')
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
                                            }),

                                        TextEntry::make('tapsi_service_fee')
                                            ->label('کارمزد سرویس')
                                            ->formatStateUsing(fn ($state): string => $state ? number_format($state).' تومان' : '—'),

                                        TextEntry::make('tapsi_voucher_fee')
                                            ->label('تخفیف واوچر')
                                            ->formatStateUsing(fn ($state): string => $state ? number_format($state).' تومان' : '—'),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('changeStatus')
                ->label('تغییر وضعیت')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->authorize(Permission::OrderEdit->value)
                ->modalHeading('تغییر وضعیت سفارش')
                ->modalDescription('وضعیت جدید سفارش را انتخاب کنید.')
                ->form([
                    Select::make('status')
                        ->label('وضعیت جدید')
                        ->options([
                            'pending' => 'در انتظار بررسی',
                            'confirmed' => 'تایید شده',
                            'completed' => 'تکمیل شده',
                            'cancelled' => 'لغو شده',
                        ])
                        ->default(fn ($record) => $record->status)
                        ->required(),
                ])
                ->action(function ($record, array $data) {
                    $record->update(['status' => $data['status']]);

                    Notification::make()
                        ->title('وضعیت سفارش با موفقیت تغییر یافت')
                        ->success()
                        ->send();

                    $this->refreshFormData(['status']);
                }),

            Action::make('syncToHesabfa')
                ->label('ارسال به حسابفا')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('warning')
                ->authorize(Permission::HesabfaSync->value)
                ->action(function ($record) {
                    $observer = app(HesabfaObserver::class);
                    $result = $observer->syncOrder($record, force: true);

                    if ($result['success']) {
                        Notification::make()
                            ->title($result['message'])
                            ->success()
                            ->send();
                    } else {
                        Notification::make()
                            ->title($result['message'])
                            ->danger()
                            ->send();
                    }

                    $this->refreshFormData(['hesabfa_contact_code', 'hesabfa_invoice_number', 'hesabfa_synced_at']);
                }),

            Action::make('syncToRahkaran')
                ->label(fn ($record): string => filled($record->rahkaran_sync_status) ? 'ارسال مجدد به راهکاران' : 'ارسال به راهکاران')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('info')
                ->authorize(Permission::HesabfaSync->value)
                ->visible(fn ($record): bool => (bool) setting('send_invoices_to_rahkaran', false) && $record->rahkaran_sync_status !== 'success')
                ->modalHeading('ارسال مجدد فاکتور به راهکاران')
                ->modalDescription('اگر ثبت فاکتور یا سریال‌ها در راهکاران انجام شده ولی پاسخ به زیوتو نرسیده باشد، ارسال مجدد ممکن است رکورد تکراری بسازد. پیش از تأیید، وضعیت فاکتور و سریال‌ها را در راهکاران بررسی کنید.')
                ->requiresConfirmation()
                ->action(function ($record): void {
                    $result = app(RahkaranInvoiceService::class)->syncOrder($record, force: true);

                    $notification = Notification::make()->title($result['message']);
                    if ($result['success']) {
                        $notification->success();
                    } else {
                        $notification->danger();
                    }
                    $notification->send();

                    $record->refresh();
                }),

            Action::make('refreshRahkaranAddressAndSync')
                ->label('اصلاح آدرس و ارسال مجدد')
                ->icon('heroicon-o-map-pin')
                ->color('warning')
                ->authorize(Permission::HesabfaSync->value)
                ->visible(fn ($record): bool => (bool) setting('send_invoices_to_rahkaran', false)
                    && $record->rahkaran_sync_status !== 'success'
                    && $record->address()->exists()
                    && $record->rahkaranInvoices()->whereNull('remote_id')->exists())
                ->modalHeading('ساخت آدرس جدید و ارسال مجدد')
                ->modalDescription('برای این مشتری یک آدرس تازه در راهکاران ساخته می‌شود و فاکتورهای ثبت‌نشده با شناسهٔ جدید ارسال می‌شوند. اگر فاکتوری قبلاً در راهکاران ثبت شده، ابتدا وضعیت آن را تطبیق دهید تا از ثبت تکراری جلوگیری شود.')
                ->requiresConfirmation()
                ->action(function ($record): void {
                    $result = app(RahkaranInvoiceService::class)->syncOrder($record, force: true, refreshCustomerAddress: true);

                    $notification = Notification::make()->title($result['message']);
                    if ($result['success']) {
                        $notification->success();
                    } else {
                        $notification->danger();
                    }
                    $notification->send();

                    $record->refresh();
                }),

            Action::make('edit')
                ->label('ویرایش')
                ->icon('heroicon-o-pencil')
                ->authorize(Permission::OrderEdit->value)
                ->url(fn ($record): string => $record ? $this->getResource()::getUrl('edit', ['record' => $record]) : '#'),
        ];
    }
}
