<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Enums\Permission;
use App\Enums\Product\Ayar;
use App\Enums\Product\MetalType;
use App\Enums\Product\ProductShape;
use App\Services\Pricing\DynamicPriceService;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Modules\Product\Models\Product;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('اطلاعات عمومی')
                    ->description('نام، آدرس محصول و توضیحات محصول')
                    ->icon('heroicon-o-information-circle')
                    ->collapsible()
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextInput::make('name')
                                    ->label('نام محصول')
                                    ->required()
                                    ->live(onBlur: true),

                                TextInput::make('slug')
                                    ->label('آدرس محصول')
                                    ->required()
                                    ->unique(ignoreRecord: true),

                                TextInput::make('sku')
                                    ->label('کد اختصاصی محصول')
                                    ->unique(ignoreRecord: true),

                                Select::make('status')
                                    ->label('وضعیت انتشار')
                                    ->options([
                                        'published' => 'منشتر شده',
                                        'draft' => 'پیش‌نویس',
                                    ])
                                    ->default('published')
                                    ->required(),

                                Select::make('visibility')
                                    ->label('نوع نمایش')
                                    ->options([
                                        'public' => 'عمومی',
                                        'private' => 'خصوصی',
                                    ])
                                    ->default('public')
                                    ->required(),

                                Toggle::make('contact_only')
                                    ->label('فقط تماس')
                                    ->helperText('خرید فقط از طریق تماس تلفنی')
                                    ->inline(false),
                            ]),

                        Grid::make(3)
                            ->schema([
                                TextInput::make('tokeniko_sku')
                                    ->label('کد توکنیکو')
                                    ->placeholder('مثلاً zioto-gold-bar-1gram-995')
                                    ->helperText('نام محصول در API توکنیکو (حالت مستقیم)'),

                                TextInput::make('tapsi_product_id')
                                    ->label('کد تپسی شاپ')
                                    ->placeholder('مثلاً ZGB5-0001-0')
                                    ->helperText('شناسه محصول در تپسی شاپ'),
                            ]),

                        Grid::make(3)
                            ->schema([
                                Select::make('metal_type')
                                    ->label('نوع')
                                    ->options(collect(MetalType::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()]))
                                    ->placeholder('انتخاب نوع')
                                    ->required()
                                    ->live(),

                                Select::make('form')
                                    ->label('نوع کالا')
                                    ->options(collect(ProductShape::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()]))
                                    ->placeholder('انتخاب نوع کالا')
                                    ->required()
                                    ->live(),

                                Select::make('ayar')
                                    ->label('عیار')
                                    ->options(collect(Ayar::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()]))
                                    ->placeholder('انتخاب عیار')
                                    ->required()
                                    ->live(),
                            ]),

                        Grid::make(3)
                            ->schema([
                                Select::make('category_id')
                                    ->label('دسته‌بندی')
                                    ->relationship('category', 'name')
                                    ->searchable()
                                    ->preload()
                                    ->placeholder('انتخاب دسته‌بندی'),

                                Select::make('brand_id')
                                    ->label('برند')
                                    ->relationship('brand', 'name')
                                    ->searchable()
                                    ->preload()
                                    ->placeholder('انتخاب برند'),
                            ]),

                        RichEditor::make('description')
                            ->label('توضیحات کامل')
                            ->fileAttachmentsDisk('public')
                            ->fileAttachmentsDirectory('products/content')
                            ->toolbarButtons([
                                ['bold', 'italic', 'underline', 'strike', 'link'],
                                ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
                                ['alignStart', 'alignCenter', 'alignEnd', 'alignJustify'],
                                ['blockquote', 'codeBlock', 'bulletList', 'orderedList'],
                                ['attachFiles', 'table', 'horizontalRule'],
                                ['highlight', 'textColor', 'details'],
                                ['undo', 'redo'],
                            ])
                            ->extraAttributes(['style' => 'min-height: 400px']),
                    ])
                    ->columnSpanFull(),

                Section::make('تنظیمات راهکاران')
                    ->description('شناسه کالا، واحد و روش رهگیری موجودی این محصول در راهکاران')
                    ->icon('heroicon-o-building-office-2')
                    ->collapsible()
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextInput::make('rahkaran_part_ref')
                                    ->label('شناسه کالا در راهکاران')
                                    ->numeric()
                                    ->minValue(1)
                                    ->helperText('برای همگام‌سازی موجودی و صدور فاکتور.'),

                                TextInput::make('rahkaran_item_code')
                                    ->label('کد کالای راهکاران')
                                    ->maxLength(100)
                                    ->unique(ignoreRecord: true),

                                TextInput::make('serial_prefix')
                                    ->label('پیشوند سریال شمش')
                                    ->maxLength(30)
                                    ->placeholder('مثلاً zft')
                                    ->helperText('بخش حروفی سریال حک‌شده روی بسته‌بندی و خود شمش.'),

                                Select::make('rahkaran_unit_ref')
                                    ->label('واحد کالا در راهکاران')
                                    ->options(config('rahkaran.units'))
                                    ->searchable()
                                    ->placeholder('انتخاب واحد راهکاران')
                                    ->helperText('واحدی که برای این محصول به راهکاران ارسال می‌شود.'),

                                Toggle::make('rahkaran_serial_tracked')
                                    ->label('رهگیری موجودی با سریال راهکاران')
                                    ->helperText('برای کالاهایی که در فایل شارژ، عامل اول سریال دارد روشن کنید. کالاهای بدون سریال فقط با تعداد موجودی انبار راهکاران کنترل می‌شوند.')
                                    ->inline(false),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make('قیمت و موجودی')
                    ->description('قیمت، وزن و موجودی انبار')
                    ->icon('heroicon-o-currency-dollar')
                    ->collapsible()
                    ->visible(fn (): bool => auth()->user()?->can(Permission::ProductPricing->value) ?? false)
                    ->schema([
                        Grid::make(4)
                            ->schema([
                                Select::make('price_type')
                                    ->label('نوع قیمت‌گذاری')
                                    ->options([
                                        'fixed' => 'قیمت ثابت',
                                        'dynamic' => 'قیمت پویا (از تابلو قیمت)',
                                    ])
                                    ->default('fixed')
                                    ->live()
                                    ->required(),

                                TextInput::make('price')
                                    ->label(fn ($get) => ((int) ($get('pack_size') ?? 1)) > 1 ? 'قیمت هر بسته' : 'قیمت')
                                    ->required(fn ($get) => ($get('price_type') ?? 'fixed') === 'fixed')
                                    ->disabled(fn ($get) => ($get('price_type') ?? 'fixed') === 'dynamic')
                                    ->dehydrated(fn ($get) => ($get('price_type') ?? 'fixed') === 'fixed')
                                    ->numeric()
                                    ->suffix('ریال')
                                    ->minValue(0)
                                    ->helperText(fn ($get) => ((int) ($get('pack_size') ?? 1)) > 1
                                        ? 'قیمت کل بسته؛ قیمت هر عدد به‌صورت خودکار محاسبه می‌شود'
                                        : null),

                                TextInput::make('pack_size')
                                    ->label('تعداد در بسته')
                                    ->numeric()
                                    ->default(1)
                                    ->minValue(1)
                                    ->maxValue(1000)
                                    ->step(1)
                                    ->live(onBlur: true)
                                    ->helperText('۱ = فروش تکی؛ بیشتر از ۱ = فروش بسته‌ای'),

                                TextInput::make('weight')
                                    ->label(fn ($get) => ((int) ($get('pack_size') ?? 1)) > 1 ? 'وزن هر عدد' : 'وزن')
                                    ->numeric()
                                    ->suffix('گرم')
                                    ->step(0.0000001)
                                    ->placeholder('مثلاً 31.1034768'),

                                TextInput::make('stock_quantity')
                                    ->label('موجودی انبار')
                                    ->required()
                                    ->numeric()
                                    ->default(0)
                                    ->minValue(0)
                                    ->helperText('بر حسب عدد واحد (تکی)، نه بسته'),

                            ]),

                        Grid::make(2)
                            ->visible(fn ($get): bool => (int) ($get('pack_size') ?? 1) > 1)
                            ->schema([
                                Select::make('base_product_id')
                                    ->label('محصول پایه (موجودی مشترک)')
                                    ->options(fn (Get $get): array => Product::query()
                                        ->whereNull('base_product_id')
                                        ->when($recordId = $get('id'), fn ($query) => $query->whereKeyNot($recordId))
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->all())
                                    ->searchable()
                                    ->preload()
                                    ->placeholder('بدون محصول پایه')
                                    ->helperText('موجودی پک از این محصول تکی محاسبه می‌شود. خالی = موجودی مستقل.'),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make('تنظیمات قیمت‌گذاری پویا')
                    ->description('تنها برای قیمت‌گذاری پویا')
                    ->icon('heroicon-o-calculator')
                    ->collapsible()
                    ->visible(fn ($get): bool => (($get('price_type') ?? 'fixed') === 'dynamic') && (auth()->user()?->can(Permission::ProductPricing->value) ?? false))
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                Select::make('price_board_item')
                                    ->label('آیتم تابلو قیمت')
                                    ->options(DynamicPriceService::METAL_OPTIONS)
                                    ->placeholder('انتخاب آیتم')
                                    ->searchable(),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make('تنظیمات حسابفا')
                    ->description('همگام‌سازی موجودی با حسابفا')
                    ->icon('heroicon-o-arrow-path')
                    ->collapsible()
                    ->visible(fn (): bool => auth()->user()?->can(Permission::HesabfaView->value) ?? false)
                    ->schema([
                        View::make('filament.components.hesabfa-stock-cards')
                            ->columnSpanFull(),

                        Grid::make(3)
                            ->hidden()
                            ->schema([
                                TextInput::make('hesabfa_physical_stock')
                                    ->disabled()
                                    ->dehydrated(),

                                TextInput::make('hesabfa_reserved_stock')
                                    ->disabled()
                                    ->dehydrated(),
                            ]),
                        Grid::make(3)
                            ->schema([
                                TextInput::make('hesabfa_manual_reserved')
                                    ->label('رزرو دستی')
                                    ->numeric()
                                    ->default(0)
                                    ->minValue(0)
                                    ->helperText('تعداد رزرو شده توسط مدیر'),

                                Toggle::make('hesabfa_exclude_from_sync')
                                    ->label('غیرفعال کردن سینک')
                                    ->helperText('موجودی این محصول از حسابفا سینک نشود')
                                    ->inline(false),

                                Toggle::make('hesabfa_stock_locked')
                                    ->label('قفل سینک')
                                    ->helperText('قفل شده وقتی موجودی دستی صفر شود')
                                    ->inline(false),
                            ]),
                        Grid::make(1)
                            ->schema([
                                TextInput::make('hesabfa_stock_synced_at')
                                    ->label('آخرین همگام‌سازی')
                                    ->disabled()
                                    ->dehydrated()
                                    ->helperText('تاریخ آخرین دریافت موجودی از حسابفا'),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
