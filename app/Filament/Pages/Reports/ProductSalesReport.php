<?php

namespace App\Filament\Pages\Reports;

use App\Enums\Permission;
use App\Support\Platform as PlatformSupport;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;
use Morilog\Jalali\Jalalian;

class ProductSalesReport extends Page
{
    protected static ?string $slug = 'reports/product-sales-report';

    protected static ?string $title = 'گزارش فروش محصولات';

    protected string $view = 'filament.pages.reports.product-sales-report';

    public ?string $dateRange = 'month';

    public ?string $dateFrom = null;

    public ?string $dateTo = null;

    public ?string $platform = null;

    public string $gateway = 'all';

    public int $periodOffset = 0;

    /** @var Collection<int, array{product_id: int|null, name: string, quantity: int, metal_type: string|null, metal_label: string, form_label: string, brand_label: string}> */
    public Collection $report;

    /**
     * @var array{
     *     total_quantity: int,
     *     product_count: int,
     *     best_seller_name: string|null,
     *     best_seller_quantity: int,
     *     best_seller_share: float,
     *     previous_quantity: int|null,
     *     comparison_label: string|null,
     *     change_quantity: int|null,
     *     change_percent: float|null,
     *     gold_quantity: int,
     *     silver_quantity: int,
     *     other_metal_quantity: int,
     *     plaque_quantity: int,
     *     bar_quantity: int,
     *     sachmeh_quantity: int,
     *     other_form_quantity: int,
     *     gold_share: float,
     *     silver_share: float,
     *     plaque_share: float,
     *     bar_share: float,
     *     sachmeh_share: float,
     *     other_form_share: float
     * }
     */
    public array $summary = [];

    public bool $submitted = false;

    public static function canAccess(): bool
    {
        return auth()->user()?->can(Permission::ManagementReportView->value) ?? false;
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-chart-bar';
    }

    public static function getNavigationLabel(): string
    {
        return 'گزارش فروش محصولات';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'گزارشات مدیریتی';
    }

    public static function getNavigationSort(): ?int
    {
        return 4;
    }

    public function mount(): void
    {
        $this->report = collect();
    }

    public function updatedDateRange(): void
    {
        $this->periodOffset = 0;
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
                        Grid::make(12)
                            ->schema([
                                Select::make('platform')
                                    ->label('پلتفرم')
                                    ->options([
                                        '' => 'همه پلتفرم‌ها',
                                        PlatformSupport::MAIN => 'زیوتو',
                                        PlatformSupport::TAPSI => 'تپسی‌شاپ',
                                        PlatformSupport::NOPAY => 'نوپی',
                                    ])
                                    ->live()
                                    ->default('')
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
                                    ->disabled(fn (Get $get): bool => ! in_array($get('platform'), ['', PlatformSupport::MAIN], true)),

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
                            ]),
                    ]),
            ]);
    }

    public function loadReport(): void
    {
        $this->submitted = true;

        [$gregorianFrom, $gregorianTo] = $this->resolveDateRange();

        $query = $this->applyOrderFilters(Order::query(), $gregorianFrom, $gregorianTo)
            ->with(['items.product.brand']);

        $items = $query->get()->flatMap->items;

        $this->report = $items
            ->groupBy(static function ($item): string {
                if ($item->product_id !== null) {
                    return 'product:'.$item->product_id;
                }

                return 'snapshot:'.mb_strtolower(trim((string) $item->product_name));
            })
            ->map(static function (Collection $items): array {
                $item = $items->first();

                return [
                    'product_id' => $item->product_id ? (int) $item->product_id : null,
                    'name' => (string) ($item->product?->name ?: $item->product_name ?: 'محصول حذف‌شده'),
                    'quantity' => (int) $items->sum(static fn ($orderItem): int => (int) $orderItem->quantity),
                    'metal_type' => $item->product?->metal_type?->value,
                    'metal_label' => $item->product?->metal_type?->label() ?? 'نامشخص',
                    'form_label' => $item->product?->form?->label() ?? 'نامشخص',
                    'brand_label' => self::brandLabel($item->product?->brand?->name, $item->product?->brand?->slug),
                ];
            })
            ->filter(static fn (array $product): bool => $product['quantity'] > 0)
            ->sort(static fn (array $a, array $b): int => ($b['quantity'] <=> $a['quantity']) ?: strnatcasecmp($a['name'], $b['name']))
            ->values();

        $this->summary = $this->buildSummary();
    }

    private static function brandLabel(?string $name, ?string $slug): string
    {
        $brand = mb_strtolower(trim(($slug ?? '').' '.($name ?? '')));

        if ($brand === '') {
            return 'نامشخص';
        }

        if (str_contains($brand, 'plus') || str_contains($brand, 'پلاس')) {
            return 'زیوتو پلاس';
        }

        if (str_contains($brand, 'zioto') || str_contains($brand, 'زیوتو')) {
            return 'زیوتو';
        }

        return (string) $name;
    }

    public function canNavigateByDay(): bool
    {
        if ($this->dateRange === 'today') {
            return true;
        }

        if ($this->dateRange !== 'custom' || blank($this->dateFrom)) {
            return false;
        }

        $from = $this->parseDate($this->dateFrom);
        $to = filled($this->dateTo) ? $this->parseDate($this->dateTo) : $from;

        return $from !== null && $from === $to;
    }

    public function selectedDayLabel(): ?string
    {
        $date = $this->selectedDay();

        return $date ? Jalalian::fromCarbon($date)->format('Y/m/d') : null;
    }

    public function previousDay(): void
    {
        $this->navigateDay(-1);
    }

    public function nextDay(): void
    {
        if (! $this->canNavigateToNextDay()) {
            return;
        }

        $this->navigateDay(1);
    }

    public function canNavigateToNextDay(): bool
    {
        $selectedDay = $this->selectedDay();

        return $selectedDay !== null && $selectedDay->lt(Jalalian::now()->toCarbon()->startOfDay());
    }

    public function canNavigateByPeriod(): bool
    {
        return in_array($this->dateRange, ['week', 'month', 'year'], true);
    }

    public function canNavigateToNextPeriod(): bool
    {
        return $this->canNavigateByPeriod() && $this->periodOffset < 0;
    }

    public function selectedPeriodLabel(): ?string
    {
        if (! $this->canNavigateByPeriod()) {
            return null;
        }

        [$start, $end] = $this->selectedPeriodDates();

        return match ($this->dateRange) {
            'week' => 'گزارش هفته '.Jalalian::fromCarbon($start->toCarbon())->format('Y/m/d').' تا '.Jalalian::fromCarbon($end->toCarbon())->format('Y/m/d'),
            'month' => 'گزارش ماه '.Jalalian::fromCarbon($start->toCarbon())->format('Y/m'),
            'year' => 'گزارش سال '.Jalalian::fromCarbon($start->toCarbon())->format('Y'),
        };
    }

    public function previousPeriod(): void
    {
        $this->navigatePeriod(-1);
    }

    public function nextPeriod(): void
    {
        if (! $this->canNavigateToNextPeriod()) {
            return;
        }

        $this->navigatePeriod(1);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveDateRange(): array
    {
        return match ($this->dateRange) {
            'week', 'month', 'year' => array_map(
                static fn (Jalalian $date): string => $date->toCarbon()->format('Y-m-d'),
                $this->selectedPeriodDates(),
            ),
            'previous_month' => array_map(
                static fn (Jalalian $date): string => $date->toCarbon()->format('Y-m-d'),
                $this->previousMonthDates(Jalalian::now()->getFirstDayOfMonth()),
            ),
            'today' => [
                Jalalian::now()->toCarbon()->startOfDay()->format('Y-m-d'),
                Jalalian::now()->toCarbon()->endOfDay()->format('Y-m-d'),
            ],
            'custom' => [
                filled($this->dateFrom) ? $this->parseDate($this->dateFrom) : null,
                filled($this->dateTo) ? $this->parseDate($this->dateTo) : ($this->dateFrom ? $this->parseDate($this->dateFrom) : null),
            ],
            default => [null, null],
        };
    }

    private function buildSummary(): array
    {
        $totalQuantity = (int) $this->report->sum('quantity');
        $bestSeller = $this->report->first();
        $previousRange = $this->resolvePreviousDateRange();
        $previousQuantity = $previousRange === null
            ? null
            : $this->totalQuantityForRange($previousRange[0], $previousRange[1]);
        $changeQuantity = $previousQuantity === null ? null : $totalQuantity - $previousQuantity;
        $changePercent = match (true) {
            $previousQuantity === null => null,
            $previousQuantity > 0 => round(($changeQuantity / $previousQuantity) * 100, 1),
            $totalQuantity === 0 => 0.0,
            default => null,
        };

        $goldQuantity = (int) $this->report->sum(static fn (array $product): int => $product['metal_type'] === 'gold' ? $product['quantity'] : 0);
        $silverQuantity = (int) $this->report->sum(static fn (array $product): int => $product['metal_type'] === 'silver' ? $product['quantity'] : 0);
        $plaqueQuantity = (int) $this->report->sum(static fn (array $product): int => $product['form_label'] === 'پلاک' ? $product['quantity'] : 0);
        $barQuantity = (int) $this->report->sum(static fn (array $product): int => $product['form_label'] === 'شمش' ? $product['quantity'] : 0);
        $sachmehQuantity = (int) $this->report->sum(static fn (array $product): int => $product['form_label'] === 'ساچمه' ? $product['quantity'] : 0);

        return [
            'total_quantity' => $totalQuantity,
            'product_count' => $this->report->count(),
            'best_seller_name' => $bestSeller['name'] ?? null,
            'best_seller_quantity' => (int) ($bestSeller['quantity'] ?? 0),
            'best_seller_share' => $totalQuantity > 0 ? round(((int) ($bestSeller['quantity'] ?? 0) / $totalQuantity) * 100, 1) : 0.0,
            'previous_quantity' => $previousQuantity,
            'comparison_label' => $previousRange === null ? null : $this->comparisonPeriodLabel(),
            'change_quantity' => $changeQuantity,
            'change_percent' => $changePercent,
            'gold_quantity' => $goldQuantity,
            'silver_quantity' => $silverQuantity,
            'other_metal_quantity' => max(0, $totalQuantity - $goldQuantity - $silverQuantity),
            'plaque_quantity' => $plaqueQuantity,
            'bar_quantity' => $barQuantity,
            'sachmeh_quantity' => $sachmehQuantity,
            'other_form_quantity' => max(0, $totalQuantity - $plaqueQuantity - $barQuantity - $sachmehQuantity),
            'gold_share' => $totalQuantity > 0 ? round(($goldQuantity / $totalQuantity) * 100, 1) : 0.0,
            'silver_share' => $totalQuantity > 0 ? round(($silverQuantity / $totalQuantity) * 100, 1) : 0.0,
            'plaque_share' => $totalQuantity > 0 ? round(($plaqueQuantity / $totalQuantity) * 100, 1) : 0.0,
            'bar_share' => $totalQuantity > 0 ? round(($barQuantity / $totalQuantity) * 100, 1) : 0.0,
            'sachmeh_share' => $totalQuantity > 0 ? round(($sachmehQuantity / $totalQuantity) * 100, 1) : 0.0,
            'other_form_share' => $totalQuantity > 0 ? round((max(0, $totalQuantity - $plaqueQuantity - $barQuantity - $sachmehQuantity) / $totalQuantity) * 100, 1) : 0.0,
        ];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function resolvePreviousDateRange(): ?array
    {
        if ($this->dateRange === 'previous_month') {
            [$previousMonthStart] = $this->previousMonthDates(Jalalian::now()->getFirstDayOfMonth());
            [$previousStart, $previousEnd] = $this->previousMonthDates($previousMonthStart);

            return [
                $previousStart->toCarbon()->format('Y-m-d'),
                $previousEnd->toCarbon()->format('Y-m-d'),
            ];
        }

        if (in_array($this->dateRange, ['week', 'month', 'year'], true)) {
            [$start, $end] = $this->selectedPeriodDates();

            $previousDates = match ($this->dateRange) {
                'week' => [$start->subDays(7), $end->subDays(7)],
                'month' => $this->previousMonthDates($start),
                'year' => $this->previousYearDates($start),
            };

            return array_map(static fn (Jalalian $date): string => $date->toCarbon()->format('Y-m-d'), $previousDates);
        }

        if ($this->dateRange === 'today') {
            $previousDay = Jalalian::now()->toCarbon()->startOfDay()->subDay()->format('Y-m-d');

            return [$previousDay, $previousDay];
        }

        if ($this->dateRange !== 'custom' || blank($this->dateFrom)) {
            return null;
        }

        $from = $this->parseDate($this->dateFrom);
        $to = filled($this->dateTo) ? $this->parseDate($this->dateTo) : $from;

        if ($from === null || $to === null || $from > $to) {
            return null;
        }

        $currentStart = Carbon::parse($from)->startOfDay();
        $currentEnd = Carbon::parse($to)->startOfDay();
        $durationInDays = (int) $currentStart->diffInDays($currentEnd) + 1;
        $previousEnd = $currentStart->copy()->subDay();
        $previousStart = $previousEnd->copy()->subDays($durationInDays - 1);

        return [$previousStart->format('Y-m-d'), $previousEnd->format('Y-m-d')];
    }

    /**
     * @return array{0: Jalalian, 1: Jalalian}
     */
    private function previousMonthDates(Jalalian $start): array
    {
        $previousStart = $start->subMonths(1);

        return [$previousStart, $previousStart->getEndDayOfMonth()];
    }

    /**
     * @return array{0: Jalalian, 1: Jalalian}
     */
    private function previousYearDates(Jalalian $start): array
    {
        $previousStart = $start->subYears(1);

        return [$previousStart, $previousStart->getEndDayOfYear()];
    }

    private function comparisonPeriodLabel(): ?string
    {
        return match ($this->dateRange) {
            'today' => 'روز قبل',
            'week' => 'هفته قبل',
            'month' => 'ماه قبل',
            'previous_month' => 'ماه قبل‌تر',
            'year' => 'سال قبل',
            'custom' => 'بازهٔ قبل',
            default => null,
        };
    }

    private function totalQuantityForRange(string $from, string $to): int
    {
        return (int) OrderItem::query()
            ->whereHas('order', fn (Builder $query): Builder => $this->applyOrderFilters($query, $from, $to))
            ->sum('quantity');
    }

    private function applyOrderFilters(Builder $query, ?string $from, ?string $to): Builder
    {
        $query->whereIn('status', ['completed', 'confirmed'])
            ->whereDoesntHave('items.product', static fn (Builder $query): Builder => $query->where('slug', 'test'));

        if (filled($this->platform)) {
            $query->where('platform', $this->platform);
        }

        if (in_array($this->platform, ['', PlatformSupport::MAIN], true) && $this->gateway !== 'all') {
            $query->whereHas('payments', function (Builder $paymentsQuery): Builder {
                return $paymentsQuery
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

        if ($from !== null) {
            $query->whereDate('created_at', '>=', $from);
        }

        if ($to !== null) {
            $query->whereDate('created_at', '<=', $to);
        }

        return $query;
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

    private function selectedDay(): ?Carbon
    {
        if (! $this->canNavigateByDay()) {
            return null;
        }

        if ($this->dateRange === 'today') {
            return Jalalian::now()->toCarbon()->startOfDay();
        }

        $date = $this->parseDate((string) $this->dateFrom);

        return $date ? Carbon::parse($date)->startOfDay() : null;
    }

    private function navigateDay(int $days): void
    {
        $date = $this->selectedDay();

        if ($date === null) {
            return;
        }

        $targetDate = Jalalian::fromCarbon($date->addDays($days))->format('Y/m/d');

        $this->dateRange = 'custom';
        $this->dateFrom = $targetDate;
        $this->dateTo = $targetDate;

        $this->loadReport();
    }

    private function navigatePeriod(int $offset): void
    {
        if (! $this->canNavigateByPeriod()) {
            return;
        }

        $targetOffset = $this->periodOffset + $offset;

        if ($targetOffset > 0) {
            return;
        }

        $this->periodOffset = $targetOffset;
        $this->loadReport();
    }

    /**
     * @return array{0: Jalalian, 1: Jalalian}
     */
    private function selectedPeriodDates(): array
    {
        $now = Jalalian::now();

        if ($this->dateRange === 'week') {
            $start = $now->getFirstDayOfWeek();
            $start = $this->periodOffset < 0 ? $start->subDays(abs($this->periodOffset) * 7) : $start;

            return [$start, $start->addDays(6)];
        }

        if ($this->dateRange === 'month') {
            $start = $now->getFirstDayOfMonth();
            $start = $this->periodOffset < 0 ? $start->subMonths(abs($this->periodOffset)) : $start;

            return [$start, $start->getEndDayOfMonth()];
        }

        if ($this->dateRange === 'year') {
            $start = $now->getFirstDayOfYear();
            $start = $this->periodOffset < 0 ? $start->subYears(abs($this->periodOffset)) : $start;

            return [$start, $start->getEndDayOfYear()];
        }

        return [$now, $now];
    }
}
