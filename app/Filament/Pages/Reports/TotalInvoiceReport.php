<?php

namespace App\Filament\Pages\Reports;

use App\Enums\Permission;
use App\Support\Platform as PlatformSupport;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Order\Models\Order;
use Morilog\Jalali\Jalalian;

class TotalInvoiceReport extends Page
{
    protected static ?string $slug = 'reports/total-invoice-report';

    protected static ?string $title = 'گزارش مجموع فاکتورها';

    protected string $view = 'filament.pages.reports.total-invoice-report';

    public static function canAccess(): bool
    {
        return auth()->user()?->can(Permission::ManagementReportView->value) ?? false;
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-document-chart-bar';
    }

    public static function getNavigationLabel(): string
    {
        return 'گزارش تعدادی ریالی فاکتورها';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'گزارشات مدیریتی';
    }

    public static function getNavigationSort(): ?int
    {
        return 1;
    }

    public ?string $dateRange = 'all';

    public ?string $dateFrom = null;

    public ?string $dateTo = null;

    public string $platform = 'all';

    public string $gateway = 'all';

    /** @var Collection<int, array{date: string, invoice_count: int, items_amount: float, adjustments_amount: float, net_amount: float, gold_count: int, gold_amount: float, silver_count: int, silver_amount: float, plaque_count: int, plaque_amount: float}> */
    public $report;

    public bool $submitted = false;

    public function mount(): void
    {
        $this->report = collect();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('فیلترها')
                    ->icon('heroicon-o-funnel')
                    ->compact()
                    ->dense()
                    ->schema([
                        Radio::make('dateRange')
                            ->label('بازه زمانی')
                            ->hiddenLabel()
                            ->options([
                                'all' => 'همه',
                                'today' => 'امروز',
                                'week' => 'هفته جاری',
                                'month' => 'ماه جاری',
                                'previous_month' => 'ماه قبل',
                                'year' => 'سال جاری',
                                'custom' => 'سفارشی',
                            ])
                            ->live()
                            ->default('all')
                            ->inline(),

                        Grid::make(2)
                            ->schema(fn (Get $get): array => $get('dateRange') === 'custom' ? [
                                DatePicker::make('dateFrom')
                                    ->label('از تاریخ')
                                    ->native(false)
                                    ->jalali()
                                    ->displayFormat('Y/m/d'),
                                DatePicker::make('dateTo')
                                    ->label('تا تاریخ')
                                    ->native(false)
                                    ->jalali()
                                    ->displayFormat('Y/m/d'),
                            ] : []),

                        Grid::make(['default' => 1, '@lg' => 12])
                            ->schema([
                                Select::make('platform')
                                    ->label('پلتفرم')
                                    ->options([
                                        'all' => 'همه پلتفرم‌ها',
                                        PlatformSupport::MAIN => 'زیوتو',
                                        PlatformSupport::TAPSI => 'تپسی‌شاپ',
                                        PlatformSupport::NOPAY => 'نوپی',
                                    ])
                                    ->live()
                                    ->default('all')
                                    ->native(false)
                                    ->selectablePlaceholder(false)
                                    ->columnSpan(['default' => 1, '@lg' => 2]),

                                Select::make('gateway')
                                    ->label('درگاه پرداخت')
                                    ->options([
                                        'all' => 'همه درگاه‌ها',
                                        'parsian' => 'پارسیان',
                                        'sadad' => 'سداد',
                                        'digipay' => 'دیجی‌پی',
                                        'smartis' => 'اسمارتیز',
                                        'kamanlend' => 'کمان‌لند',
                                        'nopay' => 'نوپی',
                                    ])
                                    ->default('all')
                                    ->native(false)
                                    ->selectablePlaceholder(false)
                                    ->columnSpan(['default' => 1, '@lg' => 2])
                                    ->visible(fn (Get $get): bool => $get('platform') === PlatformSupport::MAIN),

                            ]),
                    ]),
            ]);
    }

    public function loadReport(): void
    {
        $this->submitted = true;

        [$gregorianFrom, $gregorianTo] = $this->resolveDateRange();

        $query = Order::withoutTenantScope()
            ->whereIn('status', ['completed', 'confirmed'])
            ->whereDoesntHave('items.product', static fn ($q) => $q->where('slug', 'test'))
            ->with(['items.product']);

        if ($this->platform !== 'all') {
            $query->where('platform', $this->platform);
        }

        if ($this->platform === PlatformSupport::MAIN && $this->gateway !== 'all') {
            $query->whereHas('payments', function (Builder $paymentsQuery): void {
                $paymentsQuery
                    ->where('status', 'paid')
                    ->where('gateway', $this->gateway)
                    ->whereNotExists(static function (QueryBuilder $newerPaymentsQuery): void {
                        $newerPaymentsQuery
                            ->selectRaw('1')
                            ->from('payments as newer_payments')
                            ->whereColumn('newer_payments.order_id', 'payments.order_id')
                            ->where('newer_payments.status', 'paid')
                            ->whereColumn('newer_payments.id', '>', 'payments.id')
                            ->whereNull('newer_payments.deleted_at');
                    });
            });
        }

        if ($gregorianFrom) {
            $query->whereDate('created_at', '>=', $gregorianFrom);
        }

        if ($gregorianTo) {
            $query->whereDate('created_at', '<=', $gregorianTo);
        }

        $orders = $query->get();

        $this->report = $orders
            ->groupBy(static fn (Order $order) => $order->created_at->format('Y-m-d'))
            ->map(static function ($orders, $date) {
                $allItems = $orders->flatMap->items;
                $itemsAmount = (float) $allItems->sum('subtotal');
                $invoiceAmount = (float) $orders->sum('total_amount');

                $goldItems = $allItems->filter(
                    static fn ($item) => $item->product
                        && $item->product->metal_type?->value === 'gold'
                        && in_array($item->product->form?->value, ['shammesh', 'saachmeh'], true),
                );

                $goldCount = $orders->filter(
                    static fn ($order) => $order->items->contains(
                        static fn ($item) => $item->product
                            && $item->product->metal_type?->value === 'gold'
                            && in_array($item->product->form?->value, ['shammesh', 'saachmeh'], true),
                    ),
                )->count();

                $silverCount = $orders->filter(
                    static fn ($order) => $order->items->contains(
                        static fn ($item) => $item->product
                            && $item->product->metal_type?->value === 'silver'
                            && in_array($item->product->form?->value, ['shammesh', 'saachmeh'], true),
                    ),
                )->count();

                $silverItems = $allItems->filter(
                    static fn ($item) => $item->product
                        && $item->product->metal_type?->value === 'silver'
                        && in_array($item->product->form?->value, ['shammesh', 'saachmeh'], true),
                );

                $plaqueItems = $allItems->filter(
                    static fn ($item) => $item->product && $item->product->form?->value === 'pelak',
                );

                $plaqueCount = $orders->filter(
                    static fn ($order) => $order->items->contains(
                        static fn ($item) => $item->product && $item->product->form?->value === 'pelak',
                    ),
                )->count();

                return [
                    'date' => $date,
                    'invoice_count' => $orders->count(),
                    'items_amount' => $itemsAmount,
                    'adjustments_amount' => $invoiceAmount - $itemsAmount,
                    'net_amount' => $invoiceAmount,
                    'gold_count' => $goldCount,
                    'gold_amount' => (float) $goldItems->sum('subtotal'),
                    'silver_count' => $silverCount,
                    'silver_amount' => (float) $silverItems->sum('subtotal'),
                    'plaque_count' => $plaqueCount,
                    'plaque_amount' => (float) $plaqueItems->sum('subtotal'),
                ];
            })
            ->sortBy('date')
            ->values();
    }

    private function resolveDateRange(): array
    {
        $now = Jalalian::now();

        return match ($this->dateRange) {
            'today' => [
                $now->toCarbon()->startOfDay()->format('Y-m-d'),
                $now->toCarbon()->endOfDay()->format('Y-m-d'),
            ],
            'week' => [
                $now->getFirstDayOfWeek()->toCarbon()->format('Y-m-d'),
                $now->getEndDayOfWeek()->toCarbon()->format('Y-m-d'),
            ],
            'month' => [
                $now->getFirstDayOfMonth()->toCarbon()->format('Y-m-d'),
                $now->getEndDayOfMonth()->toCarbon()->format('Y-m-d'),
            ],
            'previous_month' => [
                $now->getFirstDayOfMonth()->subMonths(1)->toCarbon()->format('Y-m-d'),
                $now->getFirstDayOfMonth()->subMonths(1)->getEndDayOfMonth()->toCarbon()->format('Y-m-d'),
            ],
            'year' => [
                $now->getFirstDayOfYear()->toCarbon()->format('Y-m-d'),
                $now->getEndDayOfYear()->toCarbon()->format('Y-m-d'),
            ],
            'custom' => [
                filled($this->dateFrom) ? $this->parseDate($this->dateFrom) : null,
                filled($this->dateTo) ? $this->parseDate($this->dateTo) : ($this->dateFrom ? $this->parseDate($this->dateFrom) : null),
            ],
            default => [null, null],
        };
    }

    private function parseDate(string $date): ?string
    {
        try {
            if (str_contains($date, '/')) {
                $parts = explode('/', $date);

                if (count($parts) === 3 && (int) $parts[0] < 1700) {
                    return Jalalian::fromFormat('Y/m/d', $date)->toCarbon()->format('Y-m-d');
                }
            }

            return Carbon::parse($date)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
