<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    @php
        $eventLabels = [
            'RequestedRouteForEstimatedCapacity' => 'درخواست بررسی مسیر برای ظرفیت تخمینی',
            'FoundCandidateRouteToSelectForEstimatedCapacity' => 'مسیر پیشنهادی پیدا شد',
            'AwaitingForAddingParcelForEstimatedCapacity' => 'آمادهٔ افزودن بسته',
            'ParcelWasAddedToShipment' => 'بسته به مرسوله اضافه شد',
            'ParcelSelectedInitialRoute' => 'مسیر اولیهٔ بسته تأیید شد',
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
            'ParcelWasAdded' => 'بسته اضافه شد',
            'InTheRoadBeingDelivering' => 'در مسیر تحویل',
            'WasDeliveredToRecipient' => 'تحویل‌شده به گیرنده',
        ];
    @endphp

    <ol class="divide-y divide-gray-200 dark:divide-white/10">
        @forelse ($getState() ?? [] as $event)
            @php
                $title = $event->progress_type === 'ParcelWasDeliveredToRecipient'
                    ? ($event->shipment_status === 'WasDeliveredToRecipient' ? 'تحویل کل مرسوله به گیرنده' : 'تحویل بسته به گیرنده')
                    : ($eventLabels[$event->progress_type] ?? $event->progress_type ?? 'رویداد ارسال');
            @endphp

            <li class="py-3">
                <details>
                    <summary class="cursor-pointer">
                        <span class="font-medium"><bdi>{{ $title }}</bdi></span>
                        <time dir="ltr" class="mx-2 text-sm text-gray-600 dark:text-gray-400">{{ ($event->occurred_at ?? $event->created_at)->format('Y-m-d H:i:s') }}</time>
                        @unless ($event->processed_at)
                            <span class="text-sm">در انتظار پردازش</span>
                        @endunless
                    </summary>

                    <dl class="mt-2 space-y-1 text-sm">
                        @if (filled($event->progress_type))
                            <div><dt class="inline font-medium">کد رویداد</dt> <dd class="inline"><bdi class="break-all">{{ $event->progress_type }}</bdi></dd></div>
                        @endif

                        @foreach (['مرسوله' => $event->shipment_status, 'پارسل' => $event->parcel_status] as $label => $status)
                            @if (filled($status))
                                <div>
                                    <dt class="inline font-medium">{{ $label }}</dt>
                                    <dd class="inline">
                                        @isset($statusLabels[$status])
                                            {{ $statusLabels[$status] }}
                                        @endisset
                                        <bdi class="break-all">{{ $status }}</bdi>
                                    </dd>
                                </div>
                            @endif
                        @endforeach

                        <div><dt class="inline font-medium">پردازش</dt> <dd class="inline">{{ $event->processed_at ? 'پردازش‌شده' : 'در انتظار پردازش' }}</dd></div>
                    </dl>
                </details>
            </li>
        @empty
            <li>هنوز رویدادی ثبت نشده است.</li>
        @endforelse
    </ol>
</x-dynamic-component>
