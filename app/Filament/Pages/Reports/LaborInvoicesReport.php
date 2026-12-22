<?php

namespace App\Filament\Pages\Reports;

use App\Enums\Permission;
use App\Services\Pricing\DynamicPriceService;
use App\Support\Platform as PlatformSupport;
use Filament\Forms\Components\DatePicker;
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

class LaborInvoicesReport extends Page
{
    protected static ?string $slug = 'reports/labor-and-invoices-report';

    protected static ?string $title = 'گزارش اجرت و فاکتورها';

    protected string $view = 'filament.pages.reports.weight-sales-report';

    public static function canAccess(): bool
    {
        return auth()->user()?->can(Permission::ManagementReportView->value) ?? false;
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-scale';
    }

    public static function getNavigationLabel(): string
    {
        return 'گزارش اجرت و فاکتورها';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'گزارشات مدیریتی';
    }

    public static function getNavigationSort(): ?int
    {
        return 2;
    }

    public ?string $dateRange = 'month';

    public ?string $dateFrom = null;

    public ?string $dateTo = null;

    public string $platform = 'all';

    public string $gateway = 'all';

    /** @var Collection<int, array{date: string, total_rial: float, total_items: int, labor_rial: float, bar_count: int, bar_weight: float, bar_avg_weight: float, bar_rial: float, bar_price: float, gold750_count: int, gold750_weight: float, gold750_avg_weight: float, gold750_rial: float, gold750_price: float, silver_count: int, silver_weight: float, silver_avg_weight: float, silver_rial: float, silver_price: float}> */
    public $report;

    public bool $submitted = false;

    public function mount(): void
    {
        $this->report = collect();
    }

    public function form(Schema $schema): Schema
    {
        if (in_array($this::class, [self::class, DailyWeightSalesReport::class], true)) {
            $filters = [Grid::make(12)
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
                        ->columnSpan(2),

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
                        ->columnSpan(2)
                        ->disabled(fn (Get $get): bool => ! in_array($get('platform'), ['all', PlatformSupport::MAIN], true)),

                    Select::make('dateRange')
                        ->label('بازه زمانی')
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
                        ->default('month')
                        ->native(false)
                        ->selectablePlaceholder(false)
                        ->columnSpan(2),

                    DatePicker::make('dateFrom')
                        ->label('از تاریخ')
                        ->native(false)
                        ->jalali()
                        ->displayFormat('Y/m/d')
                        ->visible(fn (Get $get): bool => $get('dateRange') === 'custom')
                        ->columnSpan(2),

                    DatePicker::make('dateTo')
                        ->label('تا تاریخ')
                        ->native(false)
                        ->jalali()
                        ->displayFormat('Y/m/d')
                        ->visible(fn (Get $get): bool => $get('dateRange') === 'custom')
                        ->columnSpan(2),
                ])];
        } else {
            $filters = [Grid::make(12)
                ->schema([
                    Select::make('dateRange')
                        ->label('بازه زمانی')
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
                        ->default('month')
                        ->native(false)
                        ->selectablePlaceholder(false)
                        ->columnSpan(2),

                    DatePicker::make('dateFrom')
                        ->label('از تاریخ')
                        ->native(false)
                        ->jalali()
                        ->displayFormat('Y/m/d')
                        ->visible(fn (Get $get): bool => $get('dateRange') === 'custom')
                        ->columnSpan(2),

                    DatePicker::make('dateTo')
                        ->label('تا تاریخ')
                        ->native(false)
                        ->jalali()
                        ->displayFormat('Y/m/d')
                        ->visible(fn (Get $get): bool => $get('dateRange') === 'custom')
                        ->columnSpan(2),
                ])];
        }

        return $schema
            ->components([
                Section::make('فیلترها')
                    ->icon('heroicon-o-calendar-days')
                    ->compact()
                    ->dense()
                    ->schema($filters),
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

        if (in_array($this->platform, ['all', PlatformSupport::MAIN], true) && $this->gateway !== 'all') {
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

        $this->report = $this->buildReportRows($query->get());
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return Collection<int, array{date: string, total_rial: float, total_items: int, labor_rial: float, bar_count: int, bar_weight: float, bar_avg_weight: float, bar_rial: float, bar_price: float, gold750_count: int, gold750_weight: float, gold750_avg_weight: float, gold750_rial: float, gold750_price: float, silver_count: int, silver_weight: float, silver_avg_weight: float, silver_rial: float, silver_price: float}>
     */
    protected function buildReportRows(Collection $orders): Collection
    {
        return $orders
            ->groupBy(static fn (Order $order) => $order->created_at->format('Y-m-d'))
            ->map(static function ($orders, $date) {
                $allItems = $orders->flatMap->items;

                $barItems = $allItems->filter(
                    static fn ($item) => $item->product
                        && $item->product->metal_type?->value === 'gold'
                        && $item->product->form?->value === 'shammesh',
                );

                $gold750Items = $allItems->filter(
                    static fn ($item) => $item->product
                        && $item->product->metal_type?->value === 'gold'
                        && $item->product->form?->value !== 'shammesh',
                );

                $silverItems = $allItems->filter(
                    static fn ($item) => $item->product && $item->product->metal_type?->value === 'silver',
                );

                $barWeight = (float) $barItems->sum(fn ($item) => (float) ($item->product?->weight ?? 0) * $item->quantity);
                $gold750Weight = (float) $gold750Items->sum(fn ($item) => (float) ($item->product?->weight ?? 0) * $item->quantity);
                $silverWeight = (float) $silverItems->sum(fn ($item) => (float) ($item->product?->weight ?? 0) * $item->quantity);

                $barCount = (int) $barItems->sum('quantity');
                $gold750Count = (int) $gold750Items->sum('quantity');
                $silverCount = (int) $silverItems->sum('quantity');

                $barRial = (float) $barItems->sum('subtotal');
                $gold750Rial = (float) $gold750Items->sum('subtotal');
                $silverRial = (float) $silverItems->sum('subtotal');

                return [
                    'date' => $date,
                    'total_rial' => (float) $orders->sum('total_amount'),
                    'total_items' => (int) $allItems->sum('quantity'),
                    'labor_rial' => (float) $allItems->sum(fn ($item) => (float) ($item->labor_cost ?? 0) * $item->quantity * DynamicPriceService::RIAL_PER_TOMAN),
                    'bar_count' => $barCount,
                    'bar_weight' => $barWeight,
                    'bar_avg_weight' => $barCount > 0 ? round($barWeight / $barCount, 2) : 0,
                    'bar_rial' => $barRial,
                    'bar_price' => $barWeight > 0 ? $barRial / $barWeight : 0,
                    'gold750_count' => $gold750Count,
                    'gold750_weight' => $gold750Weight,
                    'gold750_avg_weight' => $gold750Count > 0 ? round($gold750Weight / $gold750Count, 2) : 0,
                    'gold750_rial' => $gold750Rial,
                    'gold750_price' => $gold750Weight > 0 ? $gold750Rial / $gold750Weight : 0,
                    'silver_count' => $silverCount,
                    'silver_weight' => $silverWeight,
                    'silver_avg_weight' => $silverCount > 0 ? round($silverWeight / $silverCount, 2) : 0,
                    'silver_rial' => $silverRial,
                    'silver_price' => $silverWeight > 0 ? $silverRial / $silverWeight : 0,
                ];
            })
            ->sortBy('date')
            ->values();
    }

    protected function resolveDateRange(): array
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

    protected function parseDate(string $date): ?string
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
