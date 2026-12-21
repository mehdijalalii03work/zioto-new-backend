<?php

namespace App\Filament\Pages\Reports;

use App\Enums\Product\MetalType;
use App\Enums\Product\ProductShape;
use App\Support\Platform;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Response;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;
use Morilog\Jalali\Jalalian;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DailyWeightSalesReport extends LaborInvoicesReport
{
    protected static ?string $slug = 'reports/daily-weight-sales-report';

    protected static ?string $title = 'گزارش وزنی و ریالی فروش';

    protected string $view = 'filament.pages.reports.daily-weight-sales-report';

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-scale';
    }

    public static function getNavigationLabel(): string
    {
        return 'گزارش وزنی روزانه';
    }

    public static function getNavigationSort(): ?int
    {
        return 3;
    }

    /**
     * @var array{total_rial: float, total_items: int, day_count: int}
     */
    public array $dailySummary = [
        'total_rial' => 0,
        'total_items' => 0,
        'day_count' => 0,
    ];

    public bool $tabbed = false;

    public ?string $selectedDate = null;

    public function togglePresentation(): void
    {
        $this->tabbed = ! $this->tabbed;
        $this->selectedDate = $this->report->first()['date'] ?? null;
    }

    public function selectDate(string $date): void
    {
        if ($this->report->contains(static fn (array $row): bool => $row['date'] === $date)) {
            $this->selectedDate = $date;
        }
    }

    public function exportExcel(): StreamedResponse
    {
        $this->loadReport();

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('گزارش وزنی روزانه');
        $sheet->setRightToLeft(true);
        $sheet->fromArray([
            ['تاریخ', 'گروه کالا', 'تعداد', 'وزن (گرم)', 'وزن / قلم (گرم)', 'مبلغ فروش (ریال)', 'فروش / گرم (ریال)'],
        ]);

        $excelRow = 2;
        foreach ($this->report as $day) {
            foreach ($day['categories'] as $category) {
                $sheet->fromArray([[
                    Jalalian::fromCarbon(Carbon::parse($day['date']))->format('Y/m/d'),
                    $category['label'],
                    $category['quantity'],
                    $category['weight'],
                    $category['average_weight'],
                    $category['amount'],
                    $category['price_per_gram'],
                ]], null, 'A'.$excelRow);
                $excelRow++;
            }
        }

        $sheet->getStyle('A1:G1')->getFont()->setBold(true);
        $sheet->getStyle('C2:C'.$excelRow)->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle('D2:E'.$excelRow)->getNumberFormat()->setFormatCode('#,##0.000');
        $sheet->getStyle('F2:G'.$excelRow)->getNumberFormat()->setFormatCode('#,##0');
        foreach (range('A', 'G') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        return Response::streamDownload(static function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
        }, 'daily-weight-sales-'.now()->format('Y-m-d-H-i').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function loadReport(): void
    {
        $this->submitted = true;

        [$gregorianFrom, $gregorianTo] = $this->resolveDateRange();

        $query = Order::query()
            ->where('platform', Platform::MAIN)
            ->whereIn('status', ['completed', 'confirmed'])
            ->whereDoesntHave('items.product', static fn ($query) => $query->where('slug', 'test'))
            ->with(['items.product']);

        if ($gregorianFrom) {
            $query->whereDate('created_at', '>=', $gregorianFrom);
        }

        if ($gregorianTo) {
            $query->whereDate('created_at', '<=', $gregorianTo);
        }

        $this->report = $query->get()
            ->groupBy(static fn (Order $order): string => $order->created_at->format('Y-m-d'))
            ->map(static function (Collection $orders, string $date): array {
                $items = $orders->flatMap->items;
                $categories = self::categoryDefinitions();

                foreach ($categories as $key => $category) {
                    $categoryItems = $items->filter($category['matches']);
                    $quantity = (int) $categoryItems->sum(static fn (OrderItem $item): int => (int) $item->quantity);
                    $weight = (float) $categoryItems->sum(
                        static fn (OrderItem $item): float => (float) ($item->product?->weight ?? 0) * (int) $item->quantity,
                    );
                    $amount = (float) $categoryItems->sum('subtotal');

                    $categories[$key] = [
                        'label' => $category['label'],
                        'quantity' => $quantity,
                        'weight' => $weight,
                        'average_weight' => $quantity > 0 ? $weight / $quantity : 0,
                        'amount' => $amount,
                        'price_per_gram' => $weight > 0 ? $amount / $weight : 0,
                    ];
                }

                return [
                    'date' => $date,
                    'total_rial' => (float) $orders->sum('total_amount'),
                    'total_items' => (int) $items->sum('quantity'),
                    'categories' => $categories,
                ];
            })
            ->sortBy('date')
            ->values();

        $this->dailySummary = [
            'total_rial' => (float) $this->report->sum('total_rial'),
            'total_items' => (int) $this->report->sum('total_items'),
            'day_count' => $this->report->count(),
        ];
        $this->selectedDate = $this->report->first()['date'] ?? null;
    }

    /**
     * @return array<string, array{label: string, matches: callable, quantity?: int, weight?: float, average_weight?: float, amount?: float, price_per_gram?: float}>
     */
    private static function categoryDefinitions(): array
    {
        return [
            'gold_bar' => [
                'label' => 'شمش طلا',
                'matches' => static fn (OrderItem $item): bool => $item->product?->metal_type === MetalType::Gold
                    && $item->product?->form === ProductShape::Shammesh,
            ],
            'gold_750' => [
                'label' => 'زیورآلات ۷۵۰',
                'matches' => static fn (OrderItem $item): bool => $item->product?->metal_type === MetalType::Gold
                    && ! in_array($item->product?->form, [ProductShape::Shammesh, ProductShape::Pelak], true),
            ],
            'plaque' => [
                'label' => 'پلاک',
                'matches' => static fn (OrderItem $item): bool => $item->product?->metal_type === MetalType::Gold
                    && $item->product?->form === ProductShape::Pelak,
            ],
            'silver' => [
                'label' => 'نقره',
                'matches' => static fn (OrderItem $item): bool => $item->product?->metal_type === MetalType::Silver,
            ],
        ];
    }
}
