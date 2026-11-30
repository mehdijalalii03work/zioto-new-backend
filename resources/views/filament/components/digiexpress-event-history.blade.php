<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    @php
        $eventLabels = [
            'RequestedRouteForEstimatedCapacity' => 'درخواست بررسی مسیر برای ظرفیت تخمینی',
            'FoundCandidateRouteToSelectForEstimatedCapacity' => 'مسیر پیشنهادی پیدا شد',
            'ParcelFoundCandidateRouteForSelection' => 'مسیرهای پیشنهادی برای بسته پیدا شد',
            'ParcelRequestedInitialRoute' => 'درخواست بررسی مسیر اولیهٔ بسته',
            'AwaitingForAddingParcelForEstimatedCapacity' => 'آمادهٔ افزودن بسته',
            'ParcelWasAddedToShipment' => 'بسته به مرسوله اضافه شد',
            'ParcelSelectedInitialRoute' => 'مسیر اولیهٔ بسته تأیید شد',
            'PickedUp' => 'بسته از فروشنده تحویل گرفته شد',
            'LastMileRideStart' => 'سفیر تحویل به سمت مشتری حرکت کرد',
            'FinalRide' => 'آخرین مرحلهٔ توزیع شروع شد',
            'DidOutboundFromPoint' => 'بسته از مرکز توزیع خارج شد',
            'LastMileRideEnd' => 'توزیع نهایی پایان یافت',
        ];

        $statusLabels = [
            'AwaitingForCandidateRoutesInquiryResult' => 'در انتظار نتیجهٔ بررسی مسیر',
            'AwaitingForRouteSelectionAmongFoundOnes' => 'در انتظار انتخاب مسیر',
            'AwaitingForAddingParcel' => 'در انتظار افزودن بسته',
            'AwaitingForSelectedRouteToBeStarted' => 'در انتظار شروع مسیر انتخاب‌شده',
            'AwaitingForJourneyToBeStarted' => 'در انتظار شروع ارسال',
            'AwaitingRegistration' => 'در انتظار ثبت',
            'ParcelWasAdded' => 'بسته اضافه شد',
            'InTheRoadBeingDelivering' => 'در مسیر تحویل',
            'WasDeliveredToRecipient' => 'تحویل‌شده به گیرنده',
        ];
        $days = collect($getState())->groupBy(fn ($event) => ($event->occurred_at ?? $event->created_at)->toDateString());
    @endphp

    <div class="space-y-5">
        @forelse ($days as $events)
            @php
                $firstEvent = $events->first();
                $date = \Morilog\Jalali\Jalalian::fromDateTime($firstEvent->occurred_at ?? $firstEvent->created_at);
            @endphp

            <div>
                <h3 class="rounded-lg bg-gray-50 px-3 py-2 text-sm font-semibold dark:bg-white/5">{{ $date->format('j F Y') }}</h3>

                <ol class="mt-2 divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($events as $event)
                        @php
                            $timestamp = $event->occurred_at ?? $event->created_at;
                            $isFinalDelivery = $event->progress_type === 'ParcelWasDeliveredToRecipient'
                                && $event->shipment_status === 'WasDeliveredToRecipient';

                            $title = $event->progress_type === 'ParcelWasDeliveredToRecipient'
                                ? ($isFinalDelivery ? 'تحویل کل مرسوله به گیرنده' : 'تحویل بسته به گیرنده')
                                : ($eventLabels[$event->progress_type] ?? 'به‌روزرسانی وضعیت ارسال');

                            $statuses = array_filter(['مرسوله' => $event->shipment_status, 'پارسل' => $event->parcel_status]);
                            $codes = array_filter(['رویداد' => $event->progress_type, ...$statuses]);
                        @endphp

                        <li>
                            <details class="group">
                                <summary class="grid cursor-pointer list-none grid-cols-[1rem_minmax(0,1fr)] items-center gap-x-2 gap-y-1 rounded-md px-3 py-3 hover:bg-gray-100 focus-visible:outline-2 focus-visible:outline-offset-2 dark:hover:bg-white/10 sm:grid-cols-[1rem_minmax(0,1fr)_5.5rem] [&::-webkit-details-marker]:hidden">
                                    <x-filament::icon icon="heroicon-m-chevron-left" class="size-4 text-gray-500 transition-transform group-open:-rotate-90" />
                                    <span class="flex min-w-0 flex-wrap items-center gap-2 font-medium">
                                        <bdi class="min-w-0 [overflow-wrap:anywhere]">{{ $title }}</bdi>
                                        @if ($isFinalDelivery)
                                            <x-filament::badge color="success">تحویل‌شده</x-filament::badge>
                                        @endif
                                        @unless ($event->processed_at)
                                            <x-filament::badge color="warning">در انتظار پردازش</x-filament::badge>
                                        @endunless
                                    </span>
                                    <time datetime="{{ $timestamp->toIso8601String() }}" dir="ltr" class="col-start-2 text-right text-sm text-gray-600 tabular-nums dark:text-gray-400 sm:col-start-3 sm:text-left">{{ $timestamp->format('H:i:s') }}</time>
                                </summary>

                                <div class="mx-3 mb-3 space-y-3 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                                    @if ($statuses !== [])
                                        <dl class="space-y-1">
                                            @foreach ($statuses as $label => $status)
                                                <div class="grid grid-cols-[4.5rem_minmax(0,1fr)] gap-2">
                                                    <dt class="text-gray-600 dark:text-gray-400">{{ $label }}</dt>
                                                    <dd><bdi class="[overflow-wrap:anywhere]">{{ $statusLabels[$status] ?? 'وضعیت جدید' }}</bdi></dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    @endif

                                    @if ($event->processed_at)
                                        <p class="text-gray-600 dark:text-gray-400">پردازش‌شده</p>
                                    @endif

                                    @if ($codes !== [])
                                        <dl class="space-y-1 border-t border-gray-200 pt-2 text-xs text-gray-600 dark:border-white/10 dark:text-gray-400">
                                            @foreach ($codes as $label => $code)
                                                <div class="grid grid-cols-[4.5rem_minmax(0,1fr)] gap-2">
                                                    <dt>کد {{ $label }}</dt>
                                                    <dd dir="ltr" class="text-left font-mono [overflow-wrap:anywhere]">{{ $code }}</dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    @endif
                                </div>
                            </details>
                        </li>
                    @endforeach
                </ol>
            </div>
        @empty
            <p class="text-sm text-gray-600 dark:text-gray-400">هنوز رویدادی ثبت نشده است.</p>
        @endforelse
    </div>
</x-dynamic-component>
