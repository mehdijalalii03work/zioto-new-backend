<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\Permission;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\City;
use App\Models\DigiExpressCity;
use App\Models\OrderShipping;
use App\Models\Province;
use App\Models\RahkaranInvoice;
use App\Models\ShippingMethod;
use App\Models\UserAddress;
use App\Observers\HesabfaObserver;
use App\Services\DigiExpressService;
use App\Services\DigiExpressShipmentService;
use App\Services\DigiExpressShippingAvailability;
use App\Services\DigiExpressTapsiDestinationService;
use App\Services\DigiExpressWebhookService;
use App\Services\RahkaranInvoiceService;
use App\Support\Platform;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use Modules\Order\Models\Order;
use UnexpectedValueException;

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
                                                    ->state(fn (Order $record): ?string => $record->user?->name
                                                        ?: $this->orderNoteValue($record, 'customer_name'))
                                                    ->url(fn (Order $record): ?string => $record->user
                                                        ? UserResource::getUrl('view', ['record' => $record->user])
                                                        : null)
                                                    ->openUrlInNewTab(),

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
                                                        'parsian', 'sadad' => 'info',
                                                        'digipay' => 'primary',
                                                        'kamanlend' => 'warning',
                                                        'smartis' => 'success',
                                                        'nopay' => 'danger',
                                                        default => 'gray',
                                                    })
                                                    ->formatStateUsing(fn ($state): string => match ($state) {
                                                        'parsian' => 'پارسیان',
                                                        'sadad' => 'سداد (بانک ملی)',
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

                                                TextEntry::make('shipping.carrier_code')
                                                    ->label('شرکت حمل (داخلی)')
                                                    ->placeholder('—'),

                                                TextEntry::make('shipping.tracking_number')
                                                    ->label('شماره رهگیری')
                                                    ->placeholder('—'),

                                                TextEntry::make('shipping.provider_error')
                                                    ->label('خطای آخر ارسال')
                                                    ->placeholder('—')
                                                    ->columnSpanFull(),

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
                                                        $receiverName = $this->orderReceiverName($record);

                                                        return filled($receiverName) && $receiverName !== $record->user?->name ? 'شخص دیگر' : 'خریدار';
                                                    })
                                                    ->badge()
                                                    ->color(function ($record): string {
                                                        $receiverName = $this->orderReceiverName($record);

                                                        return filled($receiverName) && $receiverName !== $record->user?->name ? 'warning' : 'success';
                                                    }),

                                                TextEntry::make('shipping.shippingMethod.name')
                                                    ->label('روش ارسال')
                                                    ->placeholder('—')
                                                    ->state(fn (Order $record): ?string => $record->shipping?->shippingMethod?->name
                                                        ?: match ($record->tapsi_delivery_method) {
                                                            'vendor' => 'ارسال فروشنده',
                                                            'platform' => 'ارسال تپسی',
                                                            'pickup' => 'تحویل حضوری',
                                                            default => null,
                                                        }),

                                                TextEntry::make('address.receiver_name')
                                                    ->label('نام گیرنده')
                                                    ->placeholder('—')
                                                    ->state(fn (Order $record): ?string => $this->orderReceiverName($record))
                                                    ->visible(function (Order $record): bool {
                                                        $receiverName = $this->orderReceiverName($record);

                                                        return filled($receiverName) && ($record->platform === Platform::TAPSI || $receiverName !== $record->user?->name);
                                                    }),

                                                TextEntry::make('address.receiver_phone')
                                                    ->label('تلفن گیرنده')
                                                    ->placeholder('—')
                                                    ->state(fn (Order $record): ?string => $this->orderReceiverPhone($record))
                                                    ->visible(function (Order $record): bool {
                                                        $receiverName = $this->orderReceiverName($record);

                                                        return filled($this->orderReceiverPhone($record))
                                                            && ($record->platform === Platform::TAPSI || $receiverName !== $record->user?->name);
                                                    }),

                                                TextEntry::make('address.province.name')
                                                    ->label('استان')
                                                    ->placeholder('—')
                                                    ->state(fn (Order $record): ?string => $record->address?->province?->name
                                                        ?: $this->orderSnapshotValue($record, 'province')
                                                        ?: $this->orderNoteValue($record, 'province')),

                                                TextEntry::make('tapsi_city')
                                                    ->label('شهر')
                                                    ->placeholder('—')
                                                    ->state(fn (Order $record): ?string => $record->address?->city?->name
                                                        ?: $this->orderSnapshotValue($record, 'city')
                                                        ?: $this->orderNoteValue($record, 'city')),

                                                TextEntry::make('address.postal_code')
                                                    ->label('کد پستی')
                                                    ->placeholder('—')
                                                    ->state(fn (Order $record): ?string => $record->address?->postal_code
                                                        ?: $this->orderSnapshotValue($record, 'postal_code')
                                                        ?: $this->orderNoteValue($record, 'postal_code')),

                                                TextEntry::make('address.receiver_national_code')
                                                    ->label('کد ملی')
                                                    ->placeholder('—')
                                                    ->state(fn (Order $record): ?string => $this->orderNationalCode($record))
                                                    ->visible(function (Order $record): bool {
                                                        $receiverName = $this->orderReceiverName($record);

                                                        return filled($this->orderNationalCode($record))
                                                            || (filled($receiverName) && $receiverName !== $record->user?->name);
                                                    }),

                                                TextEntry::make('tapsi_location')
                                                    ->label('مختصات')
                                                    ->placeholder('—')
                                                    ->state(function (Order $record): ?string {
                                                        $latitude = $this->orderSnapshotValue($record, 'latitude')
                                                            ?? $this->orderNoteValue($record, 'latitude');
                                                        $longitude = $this->orderSnapshotValue($record, 'longitude')
                                                            ?? $this->orderNoteValue($record, 'longitude');
                                                        if (blank($latitude) || blank($longitude)) {
                                                            return null;
                                                        }

                                                        return $latitude.', '.$longitude;
                                                    })
                                                    ->visible(fn (Order $record): bool => $record->platform === Platform::TAPSI),

                                            ])->columnSpanFull(),

                                        TextEntry::make('address.full_address')
                                            ->label('آدرس کامل')
                                            ->placeholder('—')
                                            ->state(fn (Order $record): ?string => $record->address?->full_address
                                                ?: $this->orderSnapshotValue($record, 'address')
                                                ?: $this->orderNoteValue($record, 'delivery_address'))
                                            ->columnSpanFull(),

                                    ])->columnSpanFull(),

                                Fieldset::make('تاریخچه وضعیت ارسال')
                                    ->schema([
                                        TextEntry::make('shipping.shipping_status')
                                            ->label('وضعیت فعلی ارسال')
                                            ->placeholder('—')
                                            ->columnSpanFull()
                                            ->badge()
                                            ->formatStateUsing(fn (?string $state): string => match ($state) {
                                                'processing' => 'در حال بررسی',
                                                'route_searching' => 'یافتن مسیر',
                                                'route_found' => 'مسیر پیدا شد',
                                                'awaiting_pickup' => 'در انتظار ارسال',
                                                'in_transit' => 'در حال ارسال',
                                                'delivered' => 'تحویل‌شده',
                                                'failed', 'manual_review' => 'نیازمند بررسی دستی',
                                                'manual_fallback' => 'شرکت جایگزین ثبت شد',
                                                'cancelled' => 'لغو شده',
                                                default => $state ?: '—',
                                            }),

                                        TextEntry::make('shipping.provider_shipment_id')
                                            ->label('شناسه مرسوله دیجی‌اکسپرس')
                                            ->placeholder('—')
                                            ->copyable(),

                                        TextEntry::make('shipping.provider_reference_id')
                                            ->label('شناسه مرجع دیجی‌اکسپرس')
                                            ->placeholder('—')
                                            ->copyable(),

                                        ViewEntry::make('digiExpressEventHistory')
                                            ->label('تاریخچه وضعیت ارسال')
                                            ->hiddenLabel()
                                            ->view('filament.components.digiexpress-event-history')
                                            ->state(fn ($record) => app(DigiExpressWebhookService::class)->recentEventsForOrder((int) $record->id))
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

                        // ==========================================
                        // سایدبار (ستون چپ در چیدمان راست‌به‌چپ)
                        // ==========================================
                        Grid::make(1)
                            ->columnSpan(1)
                            ->schema([
                                Section::make('لجستیک')
                                    ->icon('heroicon-o-truck')
                                    ->visible(fn (Order $record): bool => $this->isDigiExpressShipping($record)
                                        || ($record->platform === Platform::TAPSI && $record->shipping !== null)
                                        || $this->canChangeShippingMethod($record))
                                    ->schema([
                                        SchemaActions::make($this->getLogisticsActions())
                                            ->key('orderLogisticsActions')
                                            ->fullWidth()
                                            ->extraAttributes(['class' => 'order-logistics-actions']),
                                    ]),

                                Section::make('یادداشت‌ها')
                                    ->icon('heroicon-o-document-text')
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

                                        RepeatableEntry::make('orderNotes')
                                            ->label('یادداشت‌های داخلی')
                                            ->state(fn ($record) => $record->orderNotes()
                                                ->where('is_customer_note', false)
                                                ->limit(10)
                                                ->get())
                                            ->schema([
                                                TextEntry::make('note')->label('متن یادداشت'),
                                                TextEntry::make('created_at')->label('زمان ثبت')->dateTime('Y/m/d H:i'),
                                            ])
                                            ->visible(fn ($record): bool => $record->orderNotes()->where('is_customer_note', false)->exists())
                                            ->columnSpanFull(),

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
                        Section::make('وضعیت راهکاران')
                            ->icon('heroicon-o-building-library')
                            ->columnSpanFull()
                            ->visible(fn (Order $record): bool => filled($record->rahkaran_sync_status)
                                || filled($record->rahkaran_invoice_id) || $record->rahkaranInvoices->isNotEmpty())
                            ->afterHeader([
                                Text::make(fn (Order $record): string => $this->rahkaranSummary($record))
                                    ->badge()
                                    ->color(fn (Order $record): string => $this->rahkaranStatusColor($record->rahkaran_sync_status)),
                            ])
                            ->schema([
                                TextEntry::make('rahkaran_invoice_id')->label('شناسه فاکتور قبلی راهکاران')
                                    ->copyable()
                                    ->visible(fn (Order $record): bool => filled($record->rahkaran_invoice_id)),
                                TextEntry::make('rahkaran_sync_error')
                                    ->label('خطای ارسال')
                                    ->color('danger')
                                    ->visible(fn (Order $record): bool => filled($record->rahkaran_sync_error)
                                        && ! $record->rahkaranInvoices->contains('last_error', $record->rahkaran_sync_error)),
                                RepeatableEntry::make('rahkaranInvoices')
                                    ->label('فاکتورهای راهکاران')
                                    ->visible(fn (Order $record): bool => $record->rahkaranInvoices->isNotEmpty())
                                    ->table([
                                        TableColumn::make('حوزه فروش'),
                                        TableColumn::make('شناسه فاکتور راهکاران'),
                                        TableColumn::make('وضعیت ثبت'),
                                        TableColumn::make('سریال‌ها'),
                                    ])
                                    ->schema([
                                        TextEntry::make('sales_area_id')->hiddenLabel()
                                            ->formatStateUsing(fn (int $state): string => $this->rahkaranAreaLabel($state))
                                            ->belowContent(fn (RahkaranInvoice $record): ?Text => filled($record->last_error)
                                                ? Text::make($record->last_error)->color('danger')
                                                : null),
                                        TextEntry::make('remote_id')->hiddenLabel()->placeholder('در انتظار ثبت')->copyable(),
                                        TextEntry::make('status')->hiddenLabel()->badge()
                                            ->formatStateUsing(fn (string $state): string => $this->rahkaranStatusLabel($state))
                                            ->color(fn (string $state): string => $this->rahkaranStatusColor($state)),
                                        TextEntry::make('serial_status')->hiddenLabel()->badge()
                                            ->formatStateUsing(fn (string $state, RahkaranInvoice $record): string => empty($record->tracking_factors)
                                                ? 'نیاز ندارد'
                                                : $this->rahkaranStatusLabel($state))
                                            ->color(fn (string $state, RahkaranInvoice $record): string => empty($record->tracking_factors)
                                                ? 'gray'
                                                : $this->rahkaranStatusColor($state)),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    private function orderSnapshotData(Order $order): array
    {
        return $this->decodeOrderData($order->shipping_address_snapshot);
    }

    private function orderNotesData(Order $order): array
    {
        return $this->decodeOrderData($order->notes);
    }

    private function decodeOrderData(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function orderSnapshotValue(Order $order, string $key): mixed
    {
        return data_get($this->orderSnapshotData($order), $key);
    }

    private function orderNoteValue(Order $order, string $key): mixed
    {
        return data_get($this->orderNotesData($order), $key);
    }

    private function orderReceiverName(Order $order): ?string
    {
        $value = $order->address?->receiver_name
            ?: $this->orderSnapshotValue($order, 'full_name')
            ?: $this->orderNoteValue($order, 'receiver_name')
            ?: $this->orderNoteValue($order, 'customer_name');

        return filled($value) ? (string) $value : null;
    }

    private function orderReceiverPhone(Order $order): ?string
    {
        $value = $order->address?->receiver_phone
            ?: $this->orderSnapshotValue($order, 'phone')
            ?: $this->orderNoteValue($order, 'receiver_phone')
            ?: $this->orderNoteValue($order, 'customer_phone');

        return filled($value) ? (string) $value : null;
    }

    private function orderNationalCode(Order $order): ?string
    {
        $value = $order->address?->receiver_national_code
            ?: $this->orderNoteValue($order, 'customer_national_code')
            ?: $order->user?->national_code;

        return filled($value) ? (string) $value : null;
    }

    private function rahkaranSummary(Order $order): string
    {
        $total = $order->rahkaranInvoices->count();
        $registered = $order->rahkaranInvoices->whereNotNull('remote_id')->count();
        $status = $order->rahkaran_sync_status;

        if ($total === 0) {
            return $this->rahkaranStatusLabel($status ?? ($order->rahkaran_invoice_id ? 'success' : 'pending'));
        }

        $totalLabel = Number::format($total, locale: 'fa');
        if ($registered === $total && $status === 'success') {
            return "هر {$totalLabel} فاکتور ثبت شد";
        }

        $registeredLabel = Number::format($registered, locale: 'fa');

        return $this->rahkaranStatusLabel($status)." · {$registeredLabel} از {$totalLabel} فاکتور ثبت شد";
    }

    private function rahkaranAreaLabel(int $area): string
    {
        foreach (config('rahkaran.sales_areas', []) as $areas) {
            $type = array_search($area, $areas, true);
            $label = match ($type) {
                'gold' => 'طلا',
                'silver' => 'نقره',
                'services' => 'هزینه حمل',
                default => null,
            };

            if ($label !== null) {
                return "{$label} · ".Number::format($area, locale: 'fa');
            }
        }

        return 'حوزه '.Number::format($area, locale: 'fa');
    }

    private function rahkaranStatusLabel(?string $status): string
    {
        return match ($status) {
            'success' => 'ثبت شد',
            'failed' => 'ناموفق',
            'processing', 'submitting' => 'در حال ارسال',
            'reconciliation' => 'نیاز به تطبیق',
            'pending', null => 'در انتظار ارسال',
            default => 'وضعیت نامشخص',
        };
    }

    private function rahkaranStatusColor(?string $status): string
    {
        return match ($status) {
            'success' => 'success',
            'failed' => 'danger',
            'reconciliation' => 'warning',
            'processing', 'submitting' => 'info',
            default => 'gray',
        };
    }

    /**
     * @return array<Action>
     */
    protected function getLogisticsActions(): array
    {
        return [
            Action::make('changeShippingMethod')
                ->label('تغییر روش ارسال')
                ->icon('heroicon-o-arrows-right-left')
                ->color('gray')
                ->authorize(Permission::ShippingEdit->value)
                ->visible(fn (Order $record): bool => $this->canChangeShippingMethod($record))
                ->modalHeading('تغییر روش ارسال سفارش')
                ->modalDescription(fn (Order $record): string => $this->canMigrateTapsiShipmentToDigiExpress($record)
                    ? 'این سفارش از تپسی‌شاپ وارد شده و شماره رهگیری قبلی دارد. با انتقال به دیجی‌اکسپرس، رهگیری قبلی در یادداشت داخلی حفظ و از رهگیری فعال حذف می‌شود. قبل از ادامه مطمئن شوید مرسولهٔ قبلی تحویل شرکت حمل نشده است. هزینهٔ سفارش تغییر نمی‌کند.'
                    : 'تغییر روش ارسال فقط پیش از اتصال سفارش به شرکت حمل یا ثبت رهگیری ممکن است. هزینهٔ ارسال و مبلغ پرداخت‌شده تغییر نمی‌کند.')
                ->modalSubmitActionLabel('تغییر روش ارسال')
                ->form([
                    Select::make('shipping_method_id')
                        ->label('روش ارسال جدید')
                        ->helperText('روش‌های جایگزین مانند تیپاکس برای ثبت دستی نمایش داده می‌شوند. دیجی‌اکسپرس فقط برای مقصد دارای نگاشت تأییدشده قابل انتخاب است.')
                        ->options(fn (Order $record): array => $this->availableShippingMethodOptions($record))
                        ->searchable()
                        ->required(),
                    TextInput::make('reason')
                        ->label('دلیل تغییر')
                        ->maxLength(500)
                        ->required(),
                ])
                ->action(function (Order $record, array $data): void {
                    DB::transaction(function () use ($record, $data): void {
                        $shipping = OrderShipping::query()
                            ->where('order_id', $record->id)
                            ->lockForUpdate()
                            ->firstOrFail();
                        $newMethod = ShippingMethod::query()
                            ->whereKey($data['shipping_method_id'])
                            ->where('is_active', true)
                            ->firstOrFail();
                        $canMigrateTapsiShipment = $newMethod->code === 'digiexpress_address'
                            && $this->canMigrateTapsiShipmentToDigiExpress($record, $shipping);

                        if ($shipping->shippingMethod?->code === 'digiexpress_address'
                            || (! $this->canChangeShippingMethodData($shipping) && ! $canMigrateTapsiShipment)) {
                            throw ValidationException::withMessages([
                                'shipping_method_id' => 'این سفارش به شرکت حمل یا رهگیری متصل شده و روش ارسال آن قابل تغییر نیست.',
                            ]);
                        }

                        $address = $record->address;
                        $city = $address?->city ?? $this->resolveOrderCity($record);

                        if ($newMethod->code === 'digiexpress_address'
                            && ($city === null || app(DigiExpressShippingAvailability::class)->verifiedMapping(
                                (int) $city->id,
                                requireCheckoutEnabled: false,
                            ) === null)) {
                            throw ValidationException::withMessages([
                                'shipping_method_id' => 'روش انتخاب‌شده برای مقصد این سفارش در دسترس نیست.',
                            ]);
                        }

                        if ($newMethod->code === 'digiexpress_address' && $address === null) {
                            $address = $this->createTapsiSnapshotAddress($record, $city);
                            $record->forceFill(['user_address_id' => $address->id])->save();
                            $record->setRelation('address', $address);
                        }

                        if ((int) $shipping->shipping_method_id === (int) $newMethod->id) {
                            throw ValidationException::withMessages([
                                'shipping_method_id' => 'روش انتخاب‌شده با روش فعلی یکسان است.',
                            ]);
                        }

                        $oldMethodName = $shipping->shipping_method_name ?: $shipping->shippingMethod?->name ?: 'نامشخص';
                        $previousTrackingNumber = $canMigrateTapsiShipment ? $shipping->tracking_number : null;
                        $previousTrackingUrl = $canMigrateTapsiShipment ? $shipping->tracking_url : null;
                        $shipping->update([
                            'shipping_method_id' => $newMethod->id,
                            'shipping_method_name' => $newMethod->name,
                            ...($canMigrateTapsiShipment ? [
                                'tracking_number' => null,
                                'tracking_url' => null,
                            ] : []),
                        ]);

                        if ($canMigrateTapsiShipment) {
                            $record->addNote(
                                'رهگیری قبلی تپسی‌شاپ پیش از انتقال سفارش به دیجی‌اکسپرس حفظ شد. شماره رهگیری: '.($previousTrackingNumber ?: '—').'. لینک رهگیری: '.($previousTrackingUrl ?: '—'),
                                'shipping_method_changed',
                                false,
                            );
                        }

                        $record->addNote(
                            "روش ارسال از «{$oldMethodName}» به «{$newMethod->name}» تغییر کرد. هزینهٔ ارسال تغییر نکرد. دلیل: {$data['reason']}",
                            'shipping_method_changed',
                            false,
                        );
                    });

                    Notification::make()
                        ->title('روش ارسال سفارش تغییر کرد')
                        ->body('هزینهٔ ثبت‌شده تغییر نکرد. اگر روش جدید دیجی‌اکسپرس است، اکنون می‌توانی مرسوله را ثبت کنی.')
                        ->success()
                        ->send();

                    $this->record->refresh();
                    $this->refreshFormData(['shipping']);
                }),
            Action::make('registerDigiExpressShipment')
                ->label(fn ($record): string => $record->shipping?->shipping_status === 'cancelled'
                    ? 'ثبت مجدد در دیجی‌اکسپرس'
                    : 'ثبت در دیجی‌اکسپرس')
                ->icon('heroicon-o-truck')
                ->color('primary')
                ->authorize(Permission::ShippingEdit->value)
                ->visible(fn ($record): bool => ($record->shipping?->shippingMethod?->code === 'digiexpress_address'
                    || ($record->platform === Platform::TAPSI && $record->shipping !== null && $record->payment_status === 'paid'))
                    && ($record->shipping?->shipping_status === 'cancelled'
                        || (blank($record->shipping?->provider_shipment_id) && $record->shipping?->shipping_status !== 'manual_review')))
                ->modalHeading('ثبت مرسوله')
                ->modal(fn (Order $record): bool => $record->platform === Platform::TAPSI
                    ? (app(DigiExpressTapsiDestinationService::class)->matchingCity($record) === null
                        || blank(app(DigiExpressTapsiDestinationService::class)->snapshot($record)['address'] ?? null)
                        || app(DigiExpressShipmentService::class)->configuredParcel() === null)
                    : (app(DigiExpressShipmentService::class)->configuredParcel() === null
                        && ! $this->hasDigiExpressEstimatedCapacityDefaults()))
                ->fillForm(function (Order $record): array {
                    if ($record->platform !== Platform::TAPSI) {
                        return $this->digiExpressEstimatedCapacityDefaults();
                    }

                    $destination = app(DigiExpressTapsiDestinationService::class);
                    $city = $destination->matchingCity($record);

                    return [
                        ...$this->digiExpressEstimatedCapacityDefaults(),
                        'digi_state_id' => $city?->state_id ?? $destination->matchingStateId($record),
                        'digi_city_id' => $city?->external_id,
                        'address_line' => $destination->snapshot($record)['address'] ?? '',
                    ];
                })
                ->form([
                    Select::make('digi_state_id')->label('استان')
                        ->options(fn (): array => DigiExpressCity::query()->whereNotNull('state_id')->orderBy('state_name')->pluck('state_name', 'state_id')->all())
                        ->live()->afterStateUpdated(fn ($set) => $set('digi_city_id', null))
                        ->visible(fn (Order $record): bool => $record->platform === Platform::TAPSI)->required(),
                    Select::make('digi_city_id')->label('شهر')
                        ->options(fn ($get): array => DigiExpressCity::query()->where('state_id', $get('digi_state_id'))->orderBy('name')->pluck('name', 'external_id')->all())
                        ->searchable()->visible(fn (Order $record): bool => $record->platform === Platform::TAPSI)->required(),
                    TextInput::make('address_line')->label('آدرس')
                        ->visible(fn (Order $record): bool => $record->platform === Platform::TAPSI)->required(),
                    TextInput::make('weight_grams')->label('وزن (گرم)')->integer()->minValue(1)->required()->visible(fn (Order $record): bool => $record->platform !== Platform::TAPSI || app(DigiExpressShipmentService::class)->configuredParcel() === null),
                    TextInput::make('length_cm')->label('طول (سانتی‌متر)')->integer()->minValue(1)->required()->visible(fn (Order $record): bool => $record->platform !== Platform::TAPSI || app(DigiExpressShipmentService::class)->configuredParcel() === null),
                    TextInput::make('width_cm')->label('عرض (سانتی‌متر)')->integer()->minValue(1)->required()->visible(fn (Order $record): bool => $record->platform !== Platform::TAPSI || app(DigiExpressShipmentService::class)->configuredParcel() === null),
                    TextInput::make('height_cm')->label('ارتفاع (سانتی‌متر)')->integer()->minValue(1)->required()->visible(fn (Order $record): bool => $record->platform !== Platform::TAPSI || app(DigiExpressShipmentService::class)->configuredParcel() === null),
                ])
                ->action(function ($record, array $data): void {
                    $preparation = $record->platform === Platform::TAPSI
                        ? Arr::only($data, ['digi_state_id', 'digi_city_id', 'address_line'])
                        : [];
                    if (isset($data['weight_grams'], $data['length_cm'], $data['width_cm'], $data['height_cm'])) {
                        $preparation = [...$preparation,
                            'weight_grams' => (int) $data['weight_grams'],
                            'dimensions_cm' => [(int) $data['length_cm'], (int) $data['width_cm'], (int) $data['height_cm']],
                        ];
                    }

                    try {
                        $shipping = app(DigiExpressShipmentService::class)->register($record, $preparation, manual: true);
                    } catch (\Throwable $exception) {
                        if ($exception instanceof ValidationException) {
                            $message = collect($exception->errors())->flatten()->first() ?? 'اطلاعات ثبت مرسوله معتبر نیست.';
                            Log::channel('digiexpress')->notice('DigiExpress shipment registration was rejected', [
                                'order_id' => $record->id,
                                'validation_errors' => $exception->errors(),
                            ]);
                        } else {
                            $message = 'ثبت مرسوله با خطا روبه‌رو شد. جزئیات در لاگ برنامه ثبت شد.';
                            Log::channel('digiexpress')->error('DigiExpress shipment registration action failed', [
                                'order_id' => $record->id,
                                'exception' => $exception,
                            ]);
                        }

                        Notification::make()
                            ->title('ثبت مرسوله انجام نشد')
                            ->body($message)
                            ->danger()
                            ->persistent()
                            ->send();

                        $this->getMountedAction()?->halt();

                        return;
                    }

                    if (($shipping->shipping_status === 'manual_review') || blank($shipping->provider_shipment_id)) {
                        Notification::make()
                            ->title('ثبت مرسوله انجام نشد')
                            ->body('ثبت مرسوله تأیید نشد و سفارش برای بررسی دستی علامت‌گذاری شد. جزئیات خطا در صفحهٔ سفارش ذخیره شده است.')
                            ->danger()
                            ->persistent()
                            ->send();

                        $this->refreshFormData(['shipping']);
                        $this->getMountedAction()?->halt();

                        return;
                    }

                    Notification::make()
                        ->title('مرسوله در دیجی‌اکسپرس ثبت شد')
                        ->body('شناسه مرسوله: '.$shipping->provider_shipment_id)
                        ->success()
                        ->persistent()
                        ->send();
                    $this->refreshFormData(['shipping']);
                }),

            Action::make('saveManualCarrier')
                ->label('ثبت شرکت جایگزین')
                ->modalHeading('ثبت شرکت حمل جایگزین')
                ->modalDescription('نام شرکت حمل و شماره یا لینک رهگیری را وارد کنید.')
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->authorize(Permission::ShippingEdit->value)
                ->visible(fn (Order $record): bool => $this->isDigiExpressShipping($record))
                ->form([
                    TextInput::make('carrier_code')->label('شرکت حمل')->required()->maxLength(50),
                    TextInput::make('tracking_number')->label('شماره رهگیری')->maxLength(100),
                    TextInput::make('tracking_url')->label('لینک رهگیری')->url()->maxLength(500),
                ])
                ->action(function ($record, array $data): void {
                    $record->shipping?->forceFill($data + ['shipping_status' => 'manual_fallback'])->save();
                    Notification::make()->title('اطلاعات شرکت جایگزین ذخیره شد')->success()->send();
                    $this->refreshFormData(['shipping']);
                }),

            Action::make('recoverDigiExpressEvents')
                ->label('به‌روزرسانی وضعیت')
                ->tooltip('دریافت آخرین وضعیت ارسال از دیجی‌اکسپرس')
                ->icon('heroicon-o-arrow-path-rounded-square')
                ->color('gray')
                ->authorize(Permission::ShippingEdit->value)
                ->visible(fn (Order $record): bool => $this->isDigiExpressShipping($record))
                ->action(function ($record): void {
                    $shipping = $record->shipping;
                    if (filled($shipping?->provider_reference_id)) {
                        $feed = app(DigiExpressService::class)->webhookFeed([$shipping->provider_reference_id]);
                        app(DigiExpressWebhookService::class)->ingestFeed($feed);
                    }
                    $count = app(DigiExpressWebhookService::class)->replayUnprocessed();
                    Log::channel('digiexpress')->info('DigiExpress status recovery action completed', [
                        'order_id' => $record->id,
                        'order_shipping_id' => $shipping?->id,
                        'provider_reference_id' => $shipping?->provider_reference_id,
                        'processed_count' => $count,
                    ]);
                    Notification::make()->title("تعداد وضعیت‌های ارسال به‌روزشده: {$count}")->success()->send();
                    $this->refreshFormData(['shipping']);
                }),
            Action::make('addDigiExpressParcels')
                ->label('افزودن بسته‌های آماده‌شده')
                ->icon('heroicon-o-archive-box')
                ->authorize(Permission::ShippingEdit->value)
                ->visible(fn (Order $record): bool => $this->isDigiExpressShipping($record)
                    && filled($record->shipping?->provider_shipment_id)
                    && ! in_array($record->shipping?->shipping_status, ['cancelled', 'delivered'], true)
                    && filled($record->shipping?->estimated_capacity_dimensions_cm))
                ->form([
                    Repeater::make('parcels')->label('بسته‌ها')->schema([
                        TextInput::make('weight_grams')->label('وزن (گرم)')->numeric()->minValue(1)->required(),
                        TextInput::make('length_cm')->label('طول')->numeric()->minValue(1)->required(),
                        TextInput::make('width_cm')->label('عرض')->numeric()->minValue(1)->required(),
                        TextInput::make('height_cm')->label('ارتفاع')->numeric()->minValue(1)->required(),
                        Select::make('packaging_type')->label('بسته‌بندی')->options(['box' => 'جعبه', 'packet' => 'پاکت'])->required(),
                        Select::make('characteristic')->label('ماهیت')->options(['normal' => 'عادی', 'gold' => 'طلا'])->required(),
                    ])->columns(3)->minItems(1)->required(),
                ])
                ->action(function ($record, array $data): void {
                    $parcels = array_map(fn (array $parcel, int $index): array => [
                        'consignor_reference_id' => $record->id.'-'.now()->format('His').'-'.($index + 1),
                        'dimensionsInCMs' => [(string) $parcel['length_cm'], (string) $parcel['width_cm'], (string) $parcel['height_cm']],
                        'weight_grams' => (string) $parcel['weight_grams'],
                        'content_value_price_rials' => (string) (int) $record->total_amount,
                        'packaging_type' => $parcel['packaging_type'],
                        'characteristics' => [$parcel['characteristic']],
                        'items_description' => 'سفارش اینترنتی',
                    ], $data['parcels'], array_keys($data['parcels']));
                    try {
                        app(DigiExpressShipmentService::class)->addPreparedParcels($record->shipping, $parcels);
                    } catch (RequestException $exception) {
                        $providerResponse = $exception->response->json();
                        $providerErrorCode = data_get($providerResponse, 'error_code');
                        $providerMessage = data_get($providerResponse, 'message_fa')
                            ?: data_get($providerResponse, 'message')
                            ?: $exception->getMessage();

                        Log::channel('digiexpress')->warning('DigiExpress parcel registration action was rejected', [
                            'order_id' => $record->id,
                            'order_shipping_id' => $record->shipping?->id,
                            'provider_shipment_id' => $record->shipping?->provider_shipment_id,
                            'provider_error_code' => $providerErrorCode,
                            'provider_response' => $providerResponse,
                        ]);

                        Notification::make()
                            ->title($providerErrorCode === 1105 ? 'ظرفیت مرسوله هنوز رزرو نشده است' : 'ثبت بسته در دیجی‌اکسپرس انجام نشد')
                            ->body($providerErrorCode === 1105
                                ? 'دیجی‌اکسپرس هنوز اجازه افزودن بسته به این مرسوله را نداده است. پس از رزرو ظرفیت دوباره تلاش کنید.'
                                : (string) $providerMessage)
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    Notification::make()->title('بسته‌ها ثبت شدند')->success()->send();
                    $this->refreshFormData(['shipping']);
                }),

            Action::make('downloadDigiExpressLabel')
                ->label('دریافت لیبل پارسل')
                ->icon('heroicon-o-document-arrow-down')
                ->authorize(Permission::ShippingView->value)
                ->visible(fn ($record): bool => $record->shipping?->digiExpressParcels()->exists() ?? false)
                ->form([
                    Select::make('parcel_id')->label('پارسل')->options(fn ($record): array => $record->shipping->digiExpressParcels()->get()->mapWithKeys(fn ($parcel): array => [$parcel->id => $parcel->parcel_code ?: $parcel->consignor_reference_id])->all())->required(),
                ])
                ->action(function ($record, array $data) {
                    $parcel = $record->shipping->digiExpressParcels()->findOrFail($data['parcel_id']);
                    try {
                        $path = app(DigiExpressShipmentService::class)->downloadParcelLabel($parcel);
                    } catch (UnexpectedValueException|RequestException|ConnectionException $exception) {
                        Notification::make()
                            ->title('دریافت لیبل انجام نشد')
                            ->body($exception instanceof UnexpectedValueException
                                ? $exception->getMessage()
                                : 'دریافت فایل لیبل از دیجی‌اکسپرس با خطا روبه‌رو شد.')
                            ->danger()
                            ->send();

                        return null;
                    }

                    return Storage::disk('local')->download($path);
                }),

            Action::make('cancelDigiExpressShipment')
                ->label('لغو مرسوله')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->authorize(Permission::ShippingEdit->value)
                ->visible(fn (Order $record): bool => $this->isDigiExpressShipping($record) && filled($record->shipping?->provider_shipment_id) && ! in_array($record->shipping?->shipping_status, ['cancelled', 'delivered'], true))
                ->requiresConfirmation()
                ->action(function ($record): void {
                    try {
                        app(DigiExpressShipmentService::class)->cancel($record->shipping);
                    } catch (RequestException $exception) {
                        $providerResponse = $exception->response->json();
                        $providerErrorCode = data_get($providerResponse, 'error_code');
                        $providerMessage = data_get($providerResponse, 'message_fa')
                            ?: data_get($providerResponse, 'message')
                            ?: $exception->getMessage();

                        Log::channel('digiexpress')->warning('DigiExpress shipment cancellation action was rejected', [
                            'order_id' => $record->id,
                            'order_shipping_id' => $record->shipping?->id,
                            'provider_shipment_id' => $record->shipping?->provider_shipment_id,
                            'provider_reference_id' => $record->shipping?->provider_reference_id,
                            'provider_error_code' => $providerErrorCode,
                            'provider_response' => $providerResponse,
                        ]);

                        Notification::make()
                            ->title('لغو مرسوله در دیجی‌اکسپرس انجام نشد')
                            ->body($providerErrorCode === 1015
                                ? 'دیجی‌اکسپرس لغو را نپذیرفت، چون یکی از بسته‌ها در وضعیت «در حال لغو» است. وضعیت ارسال را به‌روزرسانی کنید و پس از مشخص‌شدن نتیجه دوباره تلاش کنید.'
                                : (string) $providerMessage)
                            ->danger()
                            ->persistent()
                            ->send();

                        $this->refreshFormData(['shipping']);

                        return;
                    }

                    Notification::make()->title('مرسوله لغو شد')->success()->send();
                    $this->refreshFormData(['shipping']);
                }),
        ];
    }

    /** @return array{weight_grams: mixed, length_cm: mixed, width_cm: mixed, height_cm: mixed} */
    private function digiExpressEstimatedCapacityDefaults(): array
    {
        return [
            'weight_grams' => config('services.digiexpress.estimated_weight_grams'),
            'length_cm' => config('services.digiexpress.estimated_length_cm'),
            'width_cm' => config('services.digiexpress.estimated_width_cm'),
            'height_cm' => config('services.digiexpress.estimated_height_cm'),
        ];
    }

    private function hasDigiExpressEstimatedCapacityDefaults(): bool
    {
        foreach ($this->digiExpressEstimatedCapacityDefaults() as $value) {
            if ((! is_int($value) && ! is_string($value)) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                return false;
            }
        }

        return true;
    }

    private function canChangeShippingMethod(Order $record): bool
    {
        $shipping = $record->shipping;

        return $shipping !== null
            && $shipping->shippingMethod?->code !== 'digiexpress_address'
            && ($this->canChangeShippingMethodData($shipping)
                || $this->canMigrateTapsiShipmentToDigiExpress($record, $shipping));
    }

    private function canMigrateTapsiShipmentToDigiExpress(Order $record, ?OrderShipping $shipping = null): bool
    {
        $shipping ??= $record->shipping;

        if ($record->platform !== Platform::TAPSI
            || $record->payment_status !== 'paid'
            || in_array($record->status, ['completed', 'cancelled'], true)
            || $shipping === null
            || $shipping->shippingMethod?->code === 'digiexpress_address'
            || (! filled($shipping->tracking_number) && ! filled($shipping->tracking_url))
            || filled($shipping->carrier_code)
            || filled($shipping->provider_shipment_id)
            || filled($shipping->provider_reference_id)
            || filled($shipping->provider_status)
            || filled($shipping->shipping_status)
            || filled($shipping->provider_error)
            || filled($shipping->delivered_at)
            || $shipping->digiExpressParcels()->exists()
            || $record->user_id === null) {
            return false;
        }

        $city = $record->address?->city ?? $this->resolveOrderCity($record);

        return $city !== null
            && app(DigiExpressShippingAvailability::class)->verifiedMapping(
                (int) $city->id,
                requireCheckoutEnabled: false,
            ) !== null
            && filled($this->tapsiShippingAddressData($record)['address_line']);
    }

    private function resolveOrderCity(Order $record): ?City
    {
        $addressData = $this->tapsiShippingAddressData($record);
        $cityName = $this->normalizeLocalityName($addressData['city_name']);
        $provinceName = $this->normalizeLocalityName($addressData['province_name']);

        if ($cityName === '' || $provinceName === '') {
            return null;
        }

        $provinces = Province::query()->get()->filter(
            fn (Province $province): bool => $this->normalizeLocalityName($province->name) === $provinceName,
        );

        if ($provinces->count() !== 1) {
            return null;
        }

        $cities = City::query()
            ->where('province_id', $provinces->first()->id)
            ->get()
            ->filter(fn (City $city): bool => $this->normalizeLocalityName($city->name) === $cityName);

        return $cities->count() === 1 ? $cities->first() : null;
    }

    private function normalizeLocalityName(string $value): string
    {
        $value = strtr(mb_strtolower(trim($value)), [
            'ي' => 'ی',
            'ك' => 'ک',
            '‌' => ' ',
            'ـ' => ' ',
        ]);
        $value = preg_replace('/\p{Mn}/u', '', $value) ?? $value;

        return preg_replace('/\s+/u', ' ', $value) ?? $value;
    }

    /** @return array{address_line:string,city_name:string,province_name:string,receiver_name:?string,receiver_phone:?string,postal_code:?string,receiver_national_code:?string,latitude:mixed,longitude:mixed} */
    private function tapsiShippingAddressData(Order $record): array
    {
        $snapshot = $this->orderSnapshotData($record);
        $notes = $this->orderNotesData($record);

        return [
            'address_line' => trim((string) ($snapshot['address'] ?? $record->shipping_address ?? $notes['delivery_address'] ?? '')),
            'city_name' => trim((string) ($snapshot['city'] ?? $notes['city'] ?? '')),
            'province_name' => trim((string) ($snapshot['province'] ?? $notes['province'] ?? '')),
            'receiver_name' => filled($snapshot['full_name'] ?? null)
                ? (string) $snapshot['full_name']
                : (filled($notes['receiver_name'] ?? null) ? (string) $notes['receiver_name'] : (filled($notes['customer_name'] ?? null) ? (string) $notes['customer_name'] : null)),
            'receiver_phone' => filled($snapshot['phone'] ?? null)
                ? (string) $snapshot['phone']
                : (filled($notes['receiver_phone'] ?? null) ? (string) $notes['receiver_phone'] : (filled($notes['customer_phone'] ?? null) ? (string) $notes['customer_phone'] : null)),
            'postal_code' => filled($snapshot['postal_code'] ?? null)
                ? (string) $snapshot['postal_code']
                : (filled($notes['postal_code'] ?? null) ? (string) $notes['postal_code'] : null),
            'receiver_national_code' => filled($notes['receiver_national_code'] ?? null)
                ? (string) $notes['receiver_national_code']
                : (filled($notes['customer_national_code'] ?? null) ? (string) $notes['customer_national_code'] : null),
            'latitude' => $notes['latitude'] ?? null,
            'longitude' => $notes['longitude'] ?? null,
        ];
    }

    private function createTapsiSnapshotAddress(Order $record, City $city): UserAddress
    {
        $addressData = $this->tapsiShippingAddressData($record);
        $userPhone = $record->user?->phone;
        $receiverPhone = $addressData['receiver_phone'] ?: $userPhone;

        if ($record->user_id === null || blank($addressData['address_line']) || blank($receiverPhone)) {
            throw ValidationException::withMessages([
                'shipping_method_id' => 'اطلاعات گیرنده یا نشانی تپسی‌شاپ برای انتقال به دیجی‌اکسپرس کامل نیست.',
            ]);
        }

        return UserAddress::query()->create([
            'user_id' => $record->user_id,
            'platform' => Platform::TAPSI,
            'label' => 'نشانی سفارش تپسی‌شاپ '.$record->order_number,
            'province_id' => $city->province_id,
            'city_id' => $city->id,
            'postal_code' => $addressData['postal_code'],
            'address_line' => $addressData['address_line'],
            'receiver_name' => $addressData['receiver_name'],
            'receiver_phone' => $receiverPhone,
            'receiver_national_code' => $addressData['receiver_national_code'],
            'latitude' => $addressData['latitude'],
            'longitude' => $addressData['longitude'],
            'is_default' => false,
            'is_billing' => false,
        ]);
    }

    private function isDigiExpressShipping(Order $record): bool
    {
        $shipping = $record->shipping;

        if ($shipping === null) {
            return false;
        }

        return $shipping->shippingMethod?->code === 'digiexpress_address'
            || $shipping->carrier_code === 'digiexpress'
            || filled($shipping->provider_shipment_id)
            || filled($shipping->provider_reference_id)
            || $shipping->digiExpressParcels()->exists();
    }

    private function canChangeShippingMethodData(OrderShipping $shipping): bool
    {
        return blank($shipping->carrier_code)
            && blank($shipping->provider_shipment_id)
            && blank($shipping->provider_reference_id)
            && blank($shipping->provider_status)
            && blank($shipping->provider_error)
            && blank($shipping->shipping_status)
            && blank($shipping->tracking_number)
            && blank($shipping->tracking_url)
            && blank($shipping->delivered_at)
            && ! $shipping->digiExpressParcels()->exists();
    }

    /** @return array<int, string> */
    private function availableShippingMethodOptions(Order $record): array
    {
        $address = $record->address;
        $city = $address?->city ?? $this->resolveOrderCity($record);
        $cityId = $city?->id;
        $provinceId = $address?->province_id ?? $city?->province_id;

        return ShippingMethod::active()
            ->get()
            ->filter(function (ShippingMethod $method) use ($record, $cityId, $provinceId): bool {
                if ((int) $method->id === (int) $record->shipping?->shipping_method_id) {
                    return false;
                }

                if (in_array($method->code, ['tipax', 'post_precious'], true)) {
                    return true;
                }

                if ($method->code === 'digiexpress_address') {
                    if ($cityId === null) {
                        return false;
                    }

                    return app(DigiExpressShippingAvailability::class)->verifiedMapping(
                        (int) $cityId,
                        requireCheckoutEnabled: false,
                    ) !== null;
                }

                return app(DigiExpressShippingAvailability::class)->isAvailable(
                    $method,
                    $cityId ? (int) $cityId : null,
                    $provinceId ? (int) $provinceId : null,
                );
            })
            ->pluck('name', 'id')
            ->all();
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
                ->modalHeading('اصلاح آدرس و ارسال مجدد')
                ->modalDescription('نشانی سفارش در راهکاران تطبیق داده می‌شود و فاکتورهای ثبت‌نشده با شناسهٔ نشانی ارسال کالا فرستاده می‌شوند. اگر فاکتوری قبلاً در راهکاران ثبت شده، ابتدا وضعیت آن را تطبیق دهید تا از ثبت تکراری جلوگیری شود.')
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
