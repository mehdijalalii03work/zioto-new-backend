@php
    $activeDateRangeLabel = match ($dateRange) {
        'today' => 'امروز',
        'week' => 'هفته جاری',
        'month' => 'ماه جاری',
        'previous_month' => 'ماه قبل',
        'year' => 'سال جاری',
        'custom' => filled($dateFrom) && filled($dateTo)
            ? $dateFrom.' تا '.$dateTo
            : (filled($dateFrom) ? 'از '.$dateFrom : (filled($dateTo) ? 'تا '.$dateTo : 'سفارشی')),
        default => null,
    };

    $activePlatformLabels = [
        'main' => 'زیوتو',
        'tapsi' => 'تپسی‌شاپ',
        'nopay' => 'نوپی',
    ];

    $activeGatewayLabels = [
        'parsian' => 'پارسیان',
        'sadad' => 'سداد',
        'digipay' => 'دیجی‌پی',
        'smartis' => 'اسمارتیز',
        'kamanlend' => 'کمان‌لند',
        'nopay' => 'نوپی',
    ];

    $activePlatformLabel = $activePlatformLabels[$platform] ?? null;
    $activeGatewayLabel = $platform === 'main' && $gateway !== 'all'
        ? ($activeGatewayLabels[$gateway] ?? null)
        : null;
@endphp

@if($activeDateRangeLabel !== null || $activePlatformLabel !== null)
    <div class="flex flex-wrap items-center gap-2" aria-label="فیلترهای انتخاب‌شده">
        @if($activeDateRangeLabel !== null)
            <span class="rounded-full border border-gray-200 bg-gray-50 px-3 py-1 text-xs font-medium text-gray-700 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">
                {{ $activeDateRangeLabel }}
            </span>
        @endif

        @if($activePlatformLabel !== null)
            <span class="rounded-full border border-primary-200 bg-primary-50 px-3 py-1 text-xs font-medium text-primary-800 dark:border-primary-400/20 dark:bg-primary-400/10 dark:text-primary-200">
                {{ $activeGatewayLabel ? $activePlatformLabel.' · '.$activeGatewayLabel : $activePlatformLabel }}
            </span>
        @endif
    </div>
@endif
