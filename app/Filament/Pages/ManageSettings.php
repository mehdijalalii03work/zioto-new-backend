<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use App\Models\Setting;
use App\Services\RahkaranInventoryService;
use App\Services\RahkaranService;
use App\Services\StockSyncService;
use App\Support\InventorySource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ManageSettings extends Page
{
    protected static ?string $slug = 'settings';

    protected static ?string $title = 'تنظیمات';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationLabel = 'تنظیمات';

    protected static string|\UnitEnum|null $navigationGroup = 'تنظیمات';

    protected static ?int $navigationSort = 7;

    protected string $view = 'filament.pages.manage-settings';

    public static function canAccess(): bool
    {
        return auth()->user()?->can(Permission::SettingView->value) ?? false;
    }

    public array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'tax_gold' => setting('tax_gold', 0),
            'tax_silver' => setting('tax_silver', 0),
            'hesabfa_api_key' => config('hesabfa.api_key'),
            'hesabfa_login_token' => config('hesabfa.login_token'),
            'hesabfa_default_project' => config('hesabfa.default_project'),
            'hesabfa_shipping_item_code' => config('hesabfa.shipping_item_code'),
            'hesabfa_installment_fee_item_code' => config('hesabfa.installment_fee_item_code'),
            'hesabfa_discount_item_code' => config('hesabfa.discount_item_code'),
            'hesabfa_black_friday_half_gram_gift_item_code' => config('hesabfa.black_friday_half_gram_gift_item_code'),
            'hesabfa_black_friday_one_gram_gift_item_code' => config('hesabfa.black_friday_one_gram_gift_item_code'),
            'hesabfa_warehouse_code' => config('hesabfa.warehouse_code'),
            'hesabfa_customer_node' => config('hesabfa.customer_node'),
            'hesabfa_customer_family' => config('hesabfa.customer_family'),
            'hesabfa_draft_invoice' => config('hesabfa.draft_invoice'),
            'hesabfa_use_current_date' => config('hesabfa.use_current_date'),
            'hesabfa_auto_sync' => config('hesabfa.auto_sync'),
            'hesabfa_sync_stock' => config('hesabfa.sync_stock'),
            'hesabfa_sync_interval' => config('hesabfa.sync_interval'),
            'hesabfa_enable_warehouse_receipt' => config('hesabfa.enable_warehouse_receipt'),
            'hesabfa_enable_reserved_stock' => config('hesabfa.enable_reserved_stock'),
            'hesabfa_webhook_secret' => config('hesabfa.webhook_secret'),
            'show_price_with_tax' => setting('show_price_with_tax', true),
            'ignore_reserved_stock' => setting('ignore_reserved_stock', true),
            'inventory_source' => setting('inventory_source', 'hesabfa'),
            'offline_serial_origin' => setting('offline_serial_origin', 'combined'),
            'rahkaran_stock_quantity_source' => setting('rahkaran_stock_quantity_source', 'stock_api'),
            'send_invoices_to_hesabfa' => setting('send_invoices_to_hesabfa', config('hesabfa.auto_sync', true)),
            'send_invoices_to_rahkaran' => setting('send_invoices_to_rahkaran', false),
            'rahkaran_serial_tracking_enabled' => setting('rahkaran_serial_tracking_enabled', false),
            'tapsi_emergency_status' => setting('tapsi_emergency_status', 'open'),
            'tapsi_auth_token' => config('tapsi.auth_token'),
            'tapsi_auth_name' => config('tapsi.auth_name'),
            'digiexpress_registration_timing' => Setting::getValue('digiexpress_registration_timing', 'after_preparation'),
            'digiexpress_estimated_length_cm' => Setting::getValue('digiexpress_estimated_length_cm'),
            'digiexpress_estimated_width_cm' => Setting::getValue('digiexpress_estimated_width_cm'),
            'digiexpress_estimated_height_cm' => Setting::getValue('digiexpress_estimated_height_cm'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('settings')
                    ->tabs([
                        Tabs\Tab::make('tax')
                            ->label('مالیات')
                            ->icon('heroicon-o-banknotes')
                            ->schema([
                                Section::make('درصد مالیات')
                                    ->description('برای هر نوع فلز می‌توانید درصد مالیات جداگانه تعیین کنید')
                                    ->icon('heroicon-o-calculator')
                                    ->schema([
                                        Grid::make(2)->schema([
                                            TextInput::make('tax_gold')
                                                ->label('درصد مالیات طلا')
                                                ->numeric()
                                                ->suffix('%')
                                                ->minValue(0)
                                                ->maxValue(100)
                                                ->step(0.01)
                                                ->default(0),
                                            TextInput::make('tax_silver')
                                                ->label('درصد مالیات نقره')
                                                ->numeric()
                                                ->suffix('%')
                                                ->minValue(0)
                                                ->maxValue(100)
                                                ->step(0.01)
                                                ->default(10),
                                        ]),
                                    ]),
                            ]),
                        Tabs\Tab::make('hesabfa')
                            ->label('حسابفا')
                            ->icon('heroicon-o-arrow-path')
                            ->schema($this->getHesabfaSchema()),
                        Tabs\Tab::make('accounting')
                            ->label('حسابداری و موجودی')
                            ->icon('heroicon-o-building-library')
                            ->schema([
                                Section::make('منبع موجودی سایت')
                                    ->description('در هر لحظه فقط منبع انتخاب‌شده موجودی قابل‌فروش سایت را تعیین می‌کند.')
                                    ->schema([
                                        Select::make('inventory_source')
                                            ->label('منبع موجودی')
                                            ->options([
                                                'hesabfa' => 'حسابفا',
                                                'rahkaran' => 'راهکاران',
                                                'offline' => 'آفلاین (ثبت ورود با اکسل)',
                                            ])
                                            ->default('hesabfa')
                                            ->live()
                                            ->required(),
                                        Select::make('offline_serial_origin')
                                            ->label('منشأ سریال‌های قابل فروش')
                                            ->options(['combined' => 'ترکیبی', 'api' => 'فقط API', 'excel' => 'فقط فایل اکسل'])
                                            ->default('combined')
                                            ->visible(fn ($get): bool => $get('inventory_source') === 'offline')
                                            ->required(),
                                        Select::make('rahkaran_stock_quantity_source')
                                            ->label('مبنای تعداد موجودی کالاهای سریالی راهکاران')
                                            ->options([
                                                'stock_api' => 'تعداد از API موجودی راهکاران (پیش‌فرض، بیشترین درخواست)',
                                                'live_serials' => 'تعداد سریال‌های فعلی راهکاران (آزمایشی، درخواست کمتر)',
                                                'stored_serials' => 'تعداد سریال‌های ذخیره‌شده در سایت (کمترین درخواست)',
                                            ])
                                            ->default('stock_api')
                                            ->helperText('در همگام‌سازی بعدی اعمال می‌شود. حالت سریال‌های ذخیره‌شده فقط از آخرین داده‌های سایت استفاده می‌کند. تعداد کالاهای غیرسریالی از API موجودی خوانده می‌شود.')
                                            ->required(),
                                    ]),
                                Section::make('ارسال فاکتور فروش')
                                    ->description('ارسال هر سفارش به هر سامانه مستقل است.')
                                    ->schema([
                                        Toggle::make('send_invoices_to_hesabfa')
                                            ->label('ارسال فاکتور به حسابفا'),
                                        Toggle::make('send_invoices_to_rahkaran')
                                            ->label('ارسال فاکتور به راهکاران')
                                            ->helperText('برای ارسال باید تنظیمات مشتری و کدهای کالا در راهکاران معتبر باشند.'),
                                    ]),
                                Section::make('رهگیری سریال')
                                    ->description('برای هر محصول، رهگیری سریال را در فرم همان محصول روشن کنید. موجودی سایر کالاها فقط از تعداد انبار راهکاران خوانده می‌شود.')
                                    ->schema([
                                        Toggle::make('rahkaran_serial_tracking_enabled')
                                            ->label('فعال‌سازی رهگیری سریال راهکاران'),
                                    ]),
                            ]),
                        Tabs\Tab::make('display')
                            ->label('نمایش')
                            ->icon('heroicon-o-eye')
                            ->schema([
                                Section::make('تنظیمات نمایش قیمت')
                                    ->description('تعیین کنید قیمت‌های نمایش داده شده در سایت با مالیات باشد یا خیر')
                                    ->icon('heroicon-o-currency-dollar')
                                    ->schema([
                                        Toggle::make('show_price_with_tax')
                                            ->label('نمایش قیمت با مالیات')
                                            ->helperText('اگر فعال باشد، قیمت محصولات با احتساب مالیات نمایش داده می‌شود'),
                                    ]),
                            ]),
                        Tabs\Tab::make('tapsi')
                            ->label('تپسی شاپ')
                            ->icon('heroicon-o-truck')
                            ->schema([
                                Section::make('تنظیمات تپسی شاپ')
                                    ->description('ارسال محصولات و قیمت‌ها به تپسی شاپ')
                                    ->icon('heroicon-o-cog-6-tooth')
                                    ->schema([
                                        Grid::make(2)->schema([
                                            TextInput::make('tapsi_auth_token')
                                                ->label('توکن احراز هویت')
                                                ->maxLength(255)
                                                ->placeholder('اختیاری - توکن ذخیره شده در دیتابیس اولویت دارد'),
                                            TextInput::make('tapsi_auth_name')
                                                ->label('نام توکن')
                                                ->maxLength(255)
                                                ->default('zioto_sync_node'),
                                        ]),
                                    ]),

                                Section::make('کلید اضطراری (Kill Switch)')
                                    ->description('با فعال کردن این گزینه، موجودی تمام محصولات ارسالی به تپسی شاپ صفر ارسال می‌شود')
                                    ->icon('heroicon-o-exclamation-triangle')
                                    ->schema([
                                        Select::make('tapsi_emergency_status')
                                            ->label('وضعیت اضطراری')
                                            ->options([
                                                'open' => 'باز (عادی)',
                                                'closed' => 'بسته (اضطراری) - موجودی صفر',
                                            ])
                                            ->default('open'),
                                    ]),
                            ]),
                        Tabs\Tab::make('digiexpress')
                            ->label('دیجی‌اکسپرس')
                            ->icon('heroicon-o-truck')
                            ->schema([
                                Section::make('نحوه ثبت مرسوله')
                                    ->description('نام دیجی‌اکسپرس به مشتری نمایش داده نمی‌شود؛ این تنظیمات فقط زمان و شیوه عملیات ارسال را مشخص می‌کنند.')
                                    ->schema([
                                        Grid::make(2)->schema([
                                            Select::make('digiexpress_registration_timing')
                                                ->label('زمان ثبت مرسوله')
                                                ->options([
                                                    'after_preparation' => 'پس از پرداخت و آماده‌سازی',
                                                    'after_payment' => 'خودکار پس از پرداخت',
                                                ])
                                                ->required(),
                                        ]),
                                        Grid::make(3)->schema([
                                            TextInput::make('digiexpress_estimated_length_cm')
                                                ->label('طول تخمینی بسته (سانتی‌متر)')
                                                ->numeric()
                                                ->minValue(1)
                                                ->maxValue(300)
                                                ->required(fn (Get $get): bool => $get('digiexpress_registration_timing') === 'after_payment'),
                                            TextInput::make('digiexpress_estimated_width_cm')
                                                ->label('عرض تخمینی بسته (سانتی‌متر)')
                                                ->numeric()
                                                ->minValue(1)
                                                ->maxValue(300)
                                                ->required(fn (Get $get): bool => $get('digiexpress_registration_timing') === 'after_payment'),
                                            TextInput::make('digiexpress_estimated_height_cm')
                                                ->label('ارتفاع تخمینی بسته (سانتی‌متر)')
                                                ->numeric()
                                                ->minValue(1)
                                                ->maxValue(300)
                                                ->required(fn (Get $get): bool => $get('digiexpress_registration_timing') === 'after_payment'),
                                        ]),
                                    ]),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testRahkaranConnection')
                ->label('آزمون اتصال راهکاران')
                ->icon('heroicon-o-signal')
                ->color('info')
                ->action(function (): void {
                    try {
                        $result = app(RahkaranService::class)->testConnection();
                        $notification = Notification::make()
                            ->title($result['success'] ? 'اتصال راهکاران برقرار است' : 'اتصال راهکاران برقرار نشد')
                            ->body((string) ($result['server_time'] ?? ''));
                        if ($result['success']) {
                            $notification->success();
                        } else {
                            $notification->danger();
                        }
                        $notification->send();
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title('آزمون اتصال راهکاران ناموفق بود')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    private function getHesabfaSchema(): array
    {
        return [
            Section::make('اعتبارنامه API')
                ->description('کلید API و توکن ورود حسابفا')
                ->icon('heroicon-o-key')
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('hesabfa_api_key')
                            ->label('کلید API')
                            ->maxLength(255),
                        TextInput::make('hesabfa_login_token')
                            ->label('توکن ورود')
                            ->maxLength(255),
                    ]),
                ]),

            Section::make('تنظیمات فاکتور')
                ->icon('heroicon-o-document-text')
                ->collapsible()
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('hesabfa_default_project')
                            ->label('نام پروژه')
                            ->default('سایت ZIOTO'),
                        TextInput::make('hesabfa_warehouse_code')
                            ->label('کد انبار')
                            ->default('11'),
                    ]),
                    Grid::make(2)->schema([
                        Toggle::make('hesabfa_draft_invoice')
                            ->label('ایجاد فاکتور به صورت پیش‌نویس'),
                        Toggle::make('hesabfa_use_current_date')
                            ->label('استفاده از تاریخ امروز'),
                    ]),
                ]),

            Section::make('کد کالاها')
                ->icon('heroicon-o-cube')
                ->collapsible()
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('hesabfa_shipping_item_code')
                            ->label('کد کالای ارسال')
                            ->maxLength(50),
                        TextInput::make('hesabfa_installment_fee_item_code')
                            ->label('کد کالای کارمزد اقساطی')
                            ->maxLength(50),
                        TextInput::make('hesabfa_discount_item_code')
                            ->label('کد کالای تخفیف')
                            ->maxLength(50),
                        TextInput::make('hesabfa_black_friday_half_gram_gift_item_code')
                            ->label('کد کالای هدیهٔ نقره نیم‌گرمی بلک‌فرایدی')
                            ->maxLength(50),
                        TextInput::make('hesabfa_black_friday_one_gram_gift_item_code')
                            ->label('کد کالای هدیهٔ نقره یک‌گرمی بلک‌فرایدی')
                            ->maxLength(50),
                    ]),
                ]),

            Section::make('تنظیمات مشتری')
                ->icon('heroicon-o-users')
                ->collapsible()
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('hesabfa_customer_node')
                            ->label('نام گره مشتریان')
                            ->default('مشتریان'),
                        TextInput::make('hesabfa_customer_family')
                            ->label('خانواده مشتریان')
                            ->default('اشخاص : مشتریان'),
                    ]),
                ]),

            Section::make('تنظیمات همگام‌سازی')
                ->icon('heroicon-o-arrow-path')
                ->collapsible()
                ->schema([
                    Grid::make(2)->schema([
                        Toggle::make('hesabfa_auto_sync')
                            ->label('همگام‌سازی خودکار سفارشات'),
                        Toggle::make('hesabfa_sync_stock')
                            ->label('همگام‌سازی موجودی از حسابفا'),
                    ]),
                    Grid::make(3)->schema([
                        TextInput::make('hesabfa_sync_interval')
                            ->label('فاصله همگام‌سازی (دقیقه)')
                            ->numeric()
                            ->default(60)
                            ->minValue(5)
                            ->maxValue(1440),
                        Toggle::make('hesabfa_enable_warehouse_receipt')
                            ->label('صدور رسید انبار خودکار'),
                        Toggle::make('hesabfa_enable_reserved_stock')
                            ->label('فعال‌سازی موجودی رزرو شده'),
                    ]),
                ]),

            Section::make('تنظیمات رزرو موجودی')
                ->description('رزرو شدن موجودی طبق روال سفارش‌ها همیشه انجام می‌شود؛ با این سوییچ می‌توانید مشخص کنید که رزرو در محاسبه موجودی قابل فروش لحاظ شود یا نه')
                ->icon('heroicon-o-bookmark-slash')
                ->collapsible()
                ->schema([
                    Toggle::make('ignore_reserved_stock')
                        ->label('نادیده گرفتن رزرو موجودی')
                        ->helperText('در حالت روشن، موجودی رزرو شده همچنان ثبت و آزاد می‌شود اما موجودی قابل فروش فقط بر اساس موجودی دریافتی از حسابفا محاسبه می‌شود. رزرو دستی محصول همچنان اعمال می‌شود.')
                        ->inline(false),
                ]),

            Section::make('وب‌هوک')
                ->icon('heroicon-o-globe-alt')
                ->collapsible()
                ->schema([
                    Textarea::make('hesabfa_webhook_secret')
                        ->label('توکن وب‌هوک')
                        ->placeholder('اختیاری - برای اعتبارسنجی درخواست‌های وب‌هوک')
                        ->rows(2),
                ])
                ->columnSpanFull(),
        ];
    }

    public function save(): void
    {
        $data = $this->form->getState();

        if (($data['digiexpress_registration_timing'] ?? 'after_preparation') === 'after_payment'
            && collect([
                $data['digiexpress_estimated_length_cm'] ?? null,
                $data['digiexpress_estimated_width_cm'] ?? null,
                $data['digiexpress_estimated_height_cm'] ?? null,
            ])->contains(fn (mixed $value): bool => ! is_numeric($value) || (float) $value <= 0)) {
            Notification::make()
                ->title('ابعاد تخمینی بسته برای ثبت خودکار الزامی است')
                ->danger()
                ->send();

            return;
        }

        $taxSettings = [
            'tax_gold' => $data['tax_gold'] ?? 0,
            'tax_silver' => $data['tax_silver'] ?? 0,
        ];

        foreach ($taxSettings as $key => $value) {
            Setting::updateOrCreate(['key' => $key], [
                'value' => (string) $value,
                'type' => 'number',
                'category' => 'tax',
                'label' => $key === 'tax_gold' ? 'درصد مالیات طلا' : 'درصد مالیات نقره',
            ]);
        }

        Setting::updateOrCreate(['key' => 'show_price_with_tax'], [
            'value' => $data['show_price_with_tax'] ? 'true' : 'false',
            'type' => 'boolean',
            'category' => 'display',
            'label' => 'نمایش قیمت با مالیات',
        ]);

        Setting::updateOrCreate(['key' => 'ignore_reserved_stock'], [
            'value' => ($data['ignore_reserved_stock'] ?? true) ? 'true' : 'false',
            'type' => 'boolean',
            'category' => 'hesabfa',
            'label' => 'نادیده گرفتن رزرو موجودی',
        ]);

        Setting::updateOrCreate(['key' => 'send_invoices_to_hesabfa'], [
            'value' => ($data['send_invoices_to_hesabfa'] ?? true) ? 'true' : 'false',
            'type' => 'boolean',
            'category' => 'accounting',
            'label' => 'ارسال فاکتور به حسابفا',
        ]);

        Setting::updateOrCreate(['key' => 'send_invoices_to_rahkaran'], [
            'value' => ($data['send_invoices_to_rahkaran'] ?? false) ? 'true' : 'false',
            'type' => 'boolean',
            'category' => 'accounting',
            'label' => 'ارسال فاکتور به راهکاران',
        ]);

        Setting::updateOrCreate(['key' => 'rahkaran_serial_tracking_enabled'], [
            'value' => ($data['rahkaran_serial_tracking_enabled'] ?? false) ? 'true' : 'false',
            'type' => 'boolean',
            'category' => 'inventory',
            'label' => 'فعال‌سازی رهگیری سریال راهکاران',
        ]);

        Setting::updateOrCreate(['key' => 'rahkaran_stock_quantity_source'], [
            'value' => $data['rahkaran_stock_quantity_source'] ?? 'stock_api',
            'type' => 'string',
            'category' => 'inventory',
            'label' => 'مبنای تعداد موجودی کالاهای سریالی راهکاران',
        ]);

        $hesabfaData = collect($data)->filter(fn ($v, $k) => str_starts_with($k, 'hesabfa_'));
        $this->saveHesabfaSettings($hesabfaData->toArray());

        $this->saveTapsiSettings($data);
        $this->saveDigiExpressSettings($data);

        $inventorySource = $data['inventory_source'] ?? 'hesabfa';
        $currentInventorySource = setting('inventory_source', 'hesabfa');
        $inventorySyncFailure = null;
        if ($inventorySource === 'offline' || $currentInventorySource === 'offline') {
            $saved = Cache::lock(InventorySource::SYNC_LOCK, 3600)->get(function () use ($data, $inventorySource): bool {
                if ($inventorySource === 'offline') {
                    Setting::updateOrCreate(['key' => 'offline_serial_origin'], [
                        'value' => $data['offline_serial_origin'] ?? 'combined',
                        'type' => 'string',
                        'category' => 'inventory',
                        'label' => 'منشأ سریال‌های قابل فروش آفلاین',
                    ]);
                }

                $this->saveInventorySource($inventorySource);

                return true;
            });
            if (! $saved) {
                Notification::make()->title('همگام‌سازی یا ثبت ورود موجودی در حال اجراست. دوباره تلاش کنید.')->warning()->send();

                return;
            }
        }

        if ($inventorySource !== 'offline' && $inventorySource !== $currentInventorySource) {
            try {
                $syncResult = $inventorySource === 'rahkaran'
                    ? app(RahkaranInventoryService::class)->syncAllSerials()
                    : app(StockSyncService::class)->syncAllStock(force: true);

                if (! ($syncResult['success'] ?? false)) {
                    $syncErrors = collect($syncResult['errors'] ?? [])
                        ->map(fn (string $error, string|int $key): string => "{$key}: {$error}")
                        ->implode('; ');

                    $inventorySyncFailure = collect([
                        $syncResult['message'] ?? null,
                        $syncErrors,
                        empty($syncResult['message']) && $syncErrors === ''
                            ? 'همگام‌سازی موجودی ناموفق بود.'
                            : null,
                    ])->filter()->implode("\n");
                }
            } catch (Throwable $exception) {
                $inventorySyncFailure = $exception->getMessage();
            }
        }

        if ($inventorySource !== 'offline' && $currentInventorySource !== 'offline') {
            $this->saveInventorySource($inventorySource);
        }

        if ($inventorySyncFailure !== null) {
            Notification::make()
                ->title('منبع موجودی تغییر کرد؛ همگام‌سازی ناقص است')
                ->body($inventorySyncFailure)
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('تنظیمات با موفقیت ذخیره شد')
            ->success()
            ->send();
    }

    private function saveDigiExpressSettings(array $data): void
    {
        $values = [
            'digiexpress_registration_timing' => [$data['digiexpress_registration_timing'] ?? 'after_preparation', 'زمان ثبت مرسوله'],
            'digiexpress_estimated_length_cm' => [$data['digiexpress_estimated_length_cm'] ?? null, 'طول تخمینی بسته'],
            'digiexpress_estimated_width_cm' => [$data['digiexpress_estimated_width_cm'] ?? null, 'عرض تخمینی بسته'],
            'digiexpress_estimated_height_cm' => [$data['digiexpress_estimated_height_cm'] ?? null, 'ارتفاع تخمینی بسته'],
        ];

        foreach ($values as $key => [$value, $label]) {
            Setting::updateOrCreate(['key' => $key], [
                'value' => (string) ($value ?? ''),
                'type' => 'string',
                'category' => 'digiexpress',
                'label' => $label,
            ]);
        }
    }

    private function saveInventorySource(string $inventorySource): void
    {
        Setting::updateOrCreate(['key' => 'inventory_source'], [
            'value' => $inventorySource,
            'type' => 'string',
            'category' => 'inventory',
            'label' => 'منبع موجودی سایت',
        ]);
    }

    private function saveTapsiSettings(array $data): void
    {
        Setting::updateOrCreate(['key' => 'tapsi_emergency_status'], [
            'value' => $data['tapsi_emergency_status'] ?? 'open',
            'type' => 'string',
            'category' => 'tapsi',
            'label' => 'وضعیت اضطراری تپسی شاپ',
        ]);

        $envPath = base_path('.env');
        $envContent = file_get_contents($envPath);

        $envMap = [
            'tapsi_auth_token' => 'TAPSI_AUTH_TOKEN',
            'tapsi_auth_name' => 'TAPSI_AUTH_NAME',
        ];

        foreach ($envMap as $formKey => $envKey) {
            if (! array_key_exists($formKey, $data)) {
                continue;
            }
            $value = $data[$formKey] ?? '';
            $envContent = $this->setEnvValue($envContent, $envKey, (string) $value);
        }

        file_put_contents($envPath, $envContent);
    }

    private function saveHesabfaSettings(array $data): void
    {
        $envPath = base_path('.env');
        $envContent = file_get_contents($envPath);

        $envMap = [
            'hesabfa_api_key' => 'HESABFA_API_KEY',
            'hesabfa_login_token' => 'HESABFA_LOGIN_TOKEN',
            'hesabfa_default_project' => 'HESABFA_DEFAULT_PROJECT',
            'hesabfa_shipping_item_code' => 'HESABFA_SHIPPING_ITEM_CODE',
            'hesabfa_installment_fee_item_code' => 'HESABFA_INSTALLMENT_FEE_ITEM_CODE',
            'hesabfa_discount_item_code' => 'HESABFA_DISCOUNT_ITEM_CODE',
            'hesabfa_black_friday_half_gram_gift_item_code' => 'HESABFA_BF_HALF_GRAM_GIFT_ITEM_CODE',
            'hesabfa_black_friday_one_gram_gift_item_code' => 'HESABFA_BF_ONE_GRAM_GIFT_ITEM_CODE',
            'hesabfa_warehouse_code' => 'HESABFA_WAREHOUSE_CODE',
            'hesabfa_customer_node' => 'HESABFA_CUSTOMER_NODE',
            'hesabfa_customer_family' => 'HESABFA_CUSTOMER_FAMILY',
            'hesabfa_draft_invoice' => 'HESABFA_DRAFT_INVOICE',
            'hesabfa_use_current_date' => 'HESABFA_USE_CURRENT_DATE',
            'hesabfa_auto_sync' => 'HESABFA_AUTO_SYNC',
            'hesabfa_sync_stock' => 'HESABFA_SYNC_STOCK',
            'hesabfa_sync_interval' => 'HESABFA_SYNC_INTERVAL',
            'hesabfa_enable_warehouse_receipt' => 'HESABFA_ENABLE_WAREHOUSE_RECEIPT',
            'hesabfa_enable_reserved_stock' => 'HESABFA_ENABLE_RESERVED_STOCK',
            'hesabfa_webhook_secret' => 'HESABFA_WEBHOOK_SECRET',
        ];

        foreach ($envMap as $formKey => $envKey) {
            if (! array_key_exists($formKey, $data)) {
                continue;
            }
            $value = $data[$formKey] ?? '';
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $envContent = $this->setEnvValue($envContent, $envKey, (string) $value);
        }

        file_put_contents($envPath, $envContent);
    }

    private function setEnvValue(string $envContent, string $key, string $value): string
    {
        $lines = explode("\n", $envContent);
        $found = false;
        $escapedValue = $this->escapeEnvValue($value);

        foreach ($lines as &$line) {
            if (str_starts_with(trim($line), $key.'=')) {
                $line = $key.'='.$escapedValue;
                $found = true;
                break;
            }
        }

        if (! $found) {
            $lines[] = $key.'='.$escapedValue;
        }

        return implode("\n", $lines);
    }

    private function escapeEnvValue(string $value): string
    {
        if ($value === '' || str_contains($value, ' ') || str_contains($value, '#') || str_contains($value, "\n") || str_starts_with($value, '"') || str_contains($value, '"')) {
            $value = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
            $value = str_replace("\n", '\\n', $value);

            return '"'.$value.'"';
        }

        return $value;
    }
}
