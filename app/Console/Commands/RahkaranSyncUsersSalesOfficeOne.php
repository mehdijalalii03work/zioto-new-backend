<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RahkaranService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('rahkaran:sync-users-sales-office-one {--apply : افزودن مرکز فروش ۱ به مشتریان پیدا‌شده} {--limit= : محدود کردن تعداد کدهای ملی برای اجرای آزمایشی}')]
#[Description('بررسی مشتریان دارای کد ملی کاربران سایت و افزودن مرکز فروش ۱ در راهکاران')]
class RahkaranSyncUsersSalesOfficeOne extends Command
{
    public function handle(RahkaranService $rahkaran): int
    {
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
                if ($rahkaran->hasCustomerSalesOffice($customerId, 1)) {
                    $alreadyAssigned++;
                    $this->line("مشتری {$customerId}: مرکز فروش ۱ را دارد.");

                    continue;
                }

                if ($this->option('apply')) {
                    $rahkaran->updateCustomerSalesOffices($customerId, [1]);
                    $this->line("مشتری {$customerId}: مرکز فروش ۱ اضافه شد.");
                } else {
                    $this->line("مشتری {$customerId}: واجد شرایط افزودن مرکز فروش ۱ است.");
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
