<?php

namespace App\Filament\Pages\Reports;

use App\Models\Setting;
use App\Support\Platform;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Modules\Order\Models\Order;

class DuelReport extends LaborInvoicesReport
{
    protected static ?string $slug = 'reports/duel';

    protected static ?string $title = 'دوئل';

    protected string $view = 'filament.pages.reports.duel';

    /** @var Collection<string, Collection<int, array<string, int|float|string>>> */
    public $reports;

    public ?string $tapsiSyncStatus = null;

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-arrows-right-left';
    }

    public static function getNavigationLabel(): string
    {
        return 'دوئل';
    }

    public static function getNavigationSort(): ?int
    {
        return 5;
    }

    public function mount(): void
    {
        parent::mount();

        $this->reports = collect([
            'parsian' => collect(),
            'sadad' => collect(),
            'site' => collect(),
            'tapsi' => collect(),
            'digipay' => collect(),
            'smartis' => collect(),
            'kamanlend' => collect(),
            'nopay' => collect(),
        ]);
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

        $query = Order::withoutTenantScope()
            ->where(static function ($query): void {
                $query->where(static function ($query): void {
                    $query->where('platform', Platform::MAIN)
                        ->whereIn('status', ['completed', 'confirmed']);
                })->orWhere(static function ($query): void {
                    $query->where('platform', Platform::TAPSI)
                        ->whereIn('status', ['completed', 'confirmed', 'pending']);
                });
            })
            ->whereDoesntHave('items.product', static fn ($query) => $query->where('slug', 'test'))
            ->with(['items.product', 'payments']);

        if ($gregorianFrom) {
            $query->whereDate('created_at', '>=', $gregorianFrom);
        }

        if ($gregorianTo) {
            $query->whereDate('created_at', '<=', $gregorianTo);
        }

        $orders = $query->get();
        $this->tapsiSyncStatus = Setting::getValue('tapsi_duel_last_error')
            ?: (Setting::getValue('tapsi_duel_backfill_complete') === '1'
                ? 'آخرین همگام‌سازی: '.(Setting::getValue('tapsi_duel_last_success_at') ?: 'نامشخص')
                : 'واردسازی سوابق تپسی‌شاپ هنوز کامل نشده است.');
        $getPaidGateway = static fn (Order $order): ?string => $order->payments
            ->where('status', 'paid')
            ->sortByDesc('id')
            ->first()?->gateway;

        $cashOrders = $orders->filter(
            static function (Order $order) use ($getPaidGateway): bool {
                return $order->platform === Platform::MAIN
                    && in_array($getPaidGateway($order), ['parsian', 'sadad'], true);
            },
        );

        $this->reports = collect([
            'parsian' => $this->buildReportRows($cashOrders->filter(
                static fn (Order $order): bool => $getPaidGateway($order) === 'parsian',
            )),
            'sadad' => $this->buildReportRows($cashOrders->filter(
                static fn (Order $order): bool => $getPaidGateway($order) === 'sadad',
            )),
            'site' => $this->buildReportRows($cashOrders),
            'digipay' => $this->buildReportRows($orders->filter(
                static fn (Order $order): bool => $order->platform === Platform::MAIN
                    && $getPaidGateway($order) === 'digipay',
            )),
            'smartis' => $this->buildReportRows($orders->filter(
                static fn (Order $order): bool => $order->platform === Platform::MAIN
                    && $getPaidGateway($order) === 'smartis',
            )),
            'kamanlend' => $this->buildReportRows($orders->filter(
                static fn (Order $order): bool => $order->platform === Platform::MAIN
                    && $getPaidGateway($order) === 'kamanlend',
            )),
            'nopay' => $this->buildReportRows($orders->filter(
                static fn (Order $order): bool => $order->platform === Platform::MAIN
                    && $getPaidGateway($order) === 'nopay',
            )),
            'tapsi' => $this->buildReportRows($orders->filter(
                static fn (Order $order): bool => $order->platform === Platform::TAPSI
                    && in_array((string) $order->tapsi_order_status_id, ['4', '9'], true),
            )),
        ]);
    }
}
