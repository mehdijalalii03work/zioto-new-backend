<x-filament-panels::page>
    <form wire:submit="loadReport">
        {{ $this->form }}

        <div class="mt-5 flex justify-end">
            <x-filament::button type="submit" icon="heroicon-o-chart-bar" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="loadReport">نمایش گزارش</span>
                <span wire:loading wire:target="loadReport">در حال بارگذاری...</span>
            </x-filament::button>
        </div>
    </form>

    @if($submitted)
        @php
            $categories = [
                'gold_bar' => ['label' => 'شمش طلا', 'class' => 'dws-gold'],
                'gold_750' => ['label' => 'زیورآلات ۷۵۰', 'class' => 'dws-jewelry'],
                'plaque' => ['label' => 'پلاک', 'class' => 'dws-plaque'],
                'silver' => ['label' => 'نقره', 'class' => 'dws-silver'],
            ];
            $categoryTotals = [];
            foreach ($categories as $key => $category) {
                $categoryTotals[$key] = ['quantity' => 0, 'weight' => 0, 'amount' => 0];
                foreach ($report as $day) {
                    $categoryTotals[$key]['quantity'] += $day['categories'][$key]['quantity'];
                    $categoryTotals[$key]['weight'] += $day['categories'][$key]['weight'];
                    $categoryTotals[$key]['amount'] += $day['categories'][$key]['amount'];
                }
            }
            $visibleDays = $tabbed
                ? $report->filter(fn ($day) => $day['date'] === $selectedDate)
                : $report;
        @endphp

        <section class="dws-report" aria-label="گزارش وزنی و ریالی فروش">
            <header class="dws-header">
                <h2>⚖️ گزارش روزانه؛ شمش طلا، زیورآلات، پلاک و نقره</h2>
                <div class="dws-actions">
                    <x-filament::button type="button" color="success" icon="heroicon-o-arrow-down-tray" wire:click="exportExcel" wire:loading.attr="disabled">
                        خروجی اکسل
                    </x-filament::button>
                    <x-filament::button :href="\App\Filament\Pages\Reports\DuelReport::getUrl()" tag="a" color="gray" icon="heroicon-o-arrows-right-left">
                        دوئل
                    </x-filament::button>
                    <x-filament::button type="button" color="gray" outlined wire:click="togglePresentation">
                        {{ $tabbed ? 'نمایش همه روزها' : 'نمایش تب‌بندی' }}
                    </x-filament::button>
                </div>
            </header>

            <div class="dws-summary">
                <span>جمع بازه: <strong><bdi dir="ltr">{{ number_format($dailySummary['total_rial']) }}</bdi></strong> ریال</span>
                <span><bdi dir="ltr">{{ number_format($dailySummary['total_items']) }}</bdi> قلم</span>
                <span><bdi dir="ltr">{{ number_format($dailySummary['day_count']) }}</bdi> روز</span>
                <span class="dws-units">وزن‌ها: گرم · مبالغ: ریال</span>
            </div>

            @if($tabbed && $report->isNotEmpty())
                <nav class="dws-tabs" aria-label="انتخاب روز">
                    @foreach($report as $day)
                        <button
                            type="button"
                            wire:click="selectDate('{{ $day['date'] }}')"
                            @class(['dws-tab', 'is-active' => $selectedDate === $day['date']])
                        >
                            {{ \Morilog\Jalali\Jalalian::fromCarbon(\Illuminate\Support\Carbon::parse($day['date']))->format('Y/m/d') }}
                        </button>
                    @endforeach
                </nav>
            @endif

            @if($report->isEmpty())
                <div class="dws-empty">در این بازه فروشی ثبت نشده است.</div>
            @else
                <div class="dws-table-wrap">
                    <table class="dws-table">
                        <thead>
                            <tr>
                                <th>تاریخ / جمع روز</th>
                                <th>گروه کالا</th>
                                <th>تعداد</th>
                                <th>وزن <small>گرم</small></th>
                                <th>وزن / قلم <small>گرم</small></th>
                                <th>مبلغ فروش <small>ریال</small></th>
                                <th>فروش / گرم <small>ریال</small></th>
                            </tr>
                        </thead>
                        @foreach($visibleDays as $day)
                            <tbody>
                                @foreach($categories as $key => $category)
                                    @php
                                        $categoryData = $day['categories'][$key];
                                        $isFirst = $loop->first;
                                        $isLast = $loop->last;
                                    @endphp
                                    <tr @class(['dws-day-end' => $isLast])>
                                        @if($isFirst)
                                            <th rowspan="4" scope="rowgroup" class="dws-day-cell">
                                                <span class="dws-day-date">{{ \Morilog\Jalali\Jalalian::fromCarbon(\Illuminate\Support\Carbon::parse($day['date']))->format('Y/m/d') }}</span>
                                                <span class="dws-day-caption">جمع فروش (ریال)</span>
                                                <strong class="dws-day-amount">{{ number_format($day['total_rial']) }}</strong>
                                                <span class="dws-day-count">{{ number_format($day['total_items']) }} قلم</span>
                                            </th>
                                        @endif
                                        <th scope="row" class="dws-group-cell">
                                            <span @class(['dws-group-tag', $category['class']])>{{ $category['label'] }}</span>
                                        </th>
                                        <td data-label="تعداد"><bdi dir="ltr">{{ number_format($categoryData['quantity']) }}</bdi></td>
                                        <td data-label="وزن (گرم)"><bdi dir="ltr">{{ number_format($categoryData['weight'], 3) }}</bdi></td>
                                        <td data-label="وزن / قلم"><bdi dir="ltr">{{ number_format($categoryData['average_weight'], 3) }}</bdi></td>
                                        <td data-label="مبلغ فروش (ریال)" class="dws-money"><bdi dir="ltr">{{ number_format($categoryData['amount']) }}</bdi></td>
                                        <td data-label="فروش / گرم (ریال)" class="dws-price"><bdi dir="ltr">{{ number_format($categoryData['price_per_gram']) }}</bdi></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                        <tfoot>
                            @foreach($categories as $key => $category)
                                @php
                                    $categoryData = $categoryTotals[$key];
                                    $averageWeight = $categoryData['quantity'] > 0 ? $categoryData['weight'] / $categoryData['quantity'] : 0;
                                    $pricePerGram = $categoryData['weight'] > 0 ? $categoryData['amount'] / $categoryData['weight'] : 0;
                                @endphp
                                <tr>
                                    @if($loop->first)
                                        <th rowspan="4" scope="rowgroup" class="dws-day-cell dws-period-cell">
                                            <span class="dws-day-date">جمع کل بازه</span>
                                            <strong class="dws-day-amount">{{ number_format($dailySummary['total_rial']) }} ریال</strong>
                                            <span class="dws-day-count">{{ number_format($dailySummary['total_items']) }} قلم</span>
                                        </th>
                                    @endif
                                    <th scope="row" class="dws-group-cell"><span @class(['dws-group-tag', $category['class']])>{{ $category['label'] }}</span></th>
                                    <td><bdi dir="ltr">{{ number_format($categoryData['quantity']) }}</bdi></td>
                                    <td><bdi dir="ltr">{{ number_format($categoryData['weight'], 3) }}</bdi></td>
                                    <td><bdi dir="ltr">{{ number_format($averageWeight, 3) }}</bdi></td>
                                    <td class="dws-money"><bdi dir="ltr">{{ number_format($categoryData['amount']) }}</bdi></td>
                                    <td class="dws-price"><bdi dir="ltr">{{ number_format($pricePerGram) }}</bdi></td>
                                </tr>
                            @endforeach
                        </tfoot>
                    </table>
                </div>
            @endif
        </section>

        <style>
            .dws-report { overflow: hidden; border: 1px solid #e8dfcf; border-radius: 12px; background: #fff; color: #202a28; box-shadow: 0 5px 22px rgba(54, 43, 25, .045); }
            .dws-header { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 1rem 1.25rem; border-bottom: 1px solid #e8dfcf; }
            .dws-header h2 { margin: 0; font-size: 1rem; font-weight: 700; }
            .dws-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
            .dws-summary { display: flex; flex-wrap: wrap; align-items: center; gap: 1.5rem; padding: .8rem 1.25rem; border-bottom: 1px solid #cfe4d8; background: #edf7f1; color: #17613e; }
            .dws-units { margin-inline-start: auto; color: #756b5b; }
            .dws-tabs { display: flex; flex-wrap: wrap; gap: .5rem; padding: .75rem 1rem; border-bottom: 1px solid #e8dfcf; }
            .dws-tab { border: 1px solid #dfccaa; border-radius: 8px; background: #fff; padding: .4rem .8rem; color: #514a3e; }
            .dws-tab.is-active { border-color: #87672c; background: #87672c; color: #fff; }
            .dws-table-wrap { width: 100%; overflow-x: auto; }
            .dws-table { width: 100%; min-width: 860px; border-collapse: collapse; text-align: center; font-size: .92rem; }
            .dws-table th, .dws-table td { padding: .45rem .45rem; border-bottom: 1px solid #f0e9de; }
            .dws-table thead th { background: #f5f0e6; color: #202a28; font-weight: 700; }
            .dws-table th small { display: block; color: #756b5b; font-size: .75rem; font-weight: 400; }
            .dws-day-cell { width: 190px; min-width: 170px; border-inline-start: 1px solid #e8dfcf; background: #faf8f3; }
            .dws-day-cell span, .dws-day-cell strong { display: block; }
            .dws-day-date { font-weight: 700; }
            .dws-day-caption { margin-top: .65rem; color: #756b5b; font-weight: 400; }
            .dws-day-amount { margin-top: .15rem; color: #17613e; }
            .dws-day-count { margin-top: .4rem; color: #756b5b; font-weight: 400; }
            .dws-group-cell { width: 160px; }
            .dws-group-tag { display: block; border-radius: 7px; padding: .32rem .55rem; font-size: .92rem; font-weight: 700; }
            .dws-gold { background: #ff9f00; color: #202a28; }
            .dws-jewelry { background: #fff200; color: #202a28; }
            .dws-plaque { background: #f5f0e6; color: #202a28; }
            .dws-silver { background: #dfccaa; color: #202a28; }
            .dws-money { font-weight: 700; }
            .dws-price { color: #514a3e; }
            .dws-day-end td, .dws-day-end th { border-bottom: 2px solid #e8dfcf; }
            .dws-period-cell { border-top: 2px solid #dfccaa; }
            .dws-table tfoot th, .dws-table tfoot td { border-top: 1px solid #dfccaa; background: #fcfaf6; }
            .dws-empty { padding: 2rem; text-align: center; color: #756b5b; }
            @media (max-width: 768px) {
                .dws-header { align-items: flex-start; flex-direction: column; }
                .dws-summary { gap: .6rem 1rem; }
                .dws-units { margin-inline-start: 0; }
            }
        </style>
    @endif
</x-filament-panels::page>
