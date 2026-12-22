<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RahkaranService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('rahkaran:sync-users-sales-office-one {--apply : افزودن مرکز فروش انتخاب‌شده به مشتریان پیدا‌شده} {--sales-office=1 : شناسه مرکز فروش (پیش‌فرض ۱)} {--limit= : محدود کردن تعداد کدهای ملی برای اجرای آزمایشی}')]
#[Description('بررسی مشتریان دارای کد ملی کاربران سایت و افزودن مرکز فروش انتخاب‌شده در راهکاران')]
class RahkaranSyncUsersSalesOfficeOne extends Command
{
    public function handle(RahkaranService $rahkaran): int
    {
        $salesOfficeId = filter_var($this->option('sales-office'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($salesOfficeId === false) {
            $this->error('شناسه مرکز فروش باید عددی بزرگ‌تر از صفر باشد.');

            return self::FAILURE;
        }

        $salesOfficeLabel = "مرکز فروش {$salesOfficeId}";
        $nationalCodes = User::query()
            ->whereNotNull('national_code')
            ->where('national_code', '!=', '')
            ->distinct()
            ->orderBy('national_code')
            ->pluck('national_code')
            ->map(fn ($nationalCode): string => trim((string) $nationalCode))
            ->filter()
            ->values();
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit !== false) {
            $nationalCodes = $nationalCodes->take($limit);
        }

        $found = 0;
        $alreadyAssigned = 0;
        $notFound = 0;
        $failed = 0;
        foreach ($nationalCodes as $nationalCode) {
            try {
                $customerId = $rahkaran->findCustomerIdByNationalId($nationalCode);
                if ($customerId === null) {
                    $notFound++;
                    $this->line("کد ملی {$nationalCode}: مشتری در راهکاران پیدا نشد.");

                    continue;
                }

                $found++;
                if ($rahkaran->hasCustomerSalesOffice($customerId, $salesOfficeId)) {
                    $alreadyAssigned++;
                    $this->line("مشتری {$customerId}: {$salesOfficeLabel} را دارد.");

                    continue;
                }

                if ($this->option('apply')) {
                    $rahkaran->updateCustomerSalesOffices($customerId, [$salesOfficeId]);
                    $this->line("مشتری {$customerId}: {$salesOfficeLabel} اضافه شد.");
                } else {
                    $this->line("مشتری {$customerId}: واجد شرایط افزودن {$salesOfficeLabel} است.");
                }
            } catch (Throwable $exception) {
                $failed++;
                $this->warn("کد ملی {$nationalCode}: {$exception->getMessage()}");
            }
        }

        $this->info("کدهای بررسی‌شده: {$nationalCodes->count()}، مشتری پیدا‌شده: {$found}، ازقبل‌متصل: {$alreadyAssigned}، پیدا‌نشده: {$notFound}، خطا: {$failed}");
        if (! $this->option('apply')) {
            $this->info('پیش‌نمایش بود؛ برای افزودن مرکز فروش، گزینهٔ --apply را اضافه کنید.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
