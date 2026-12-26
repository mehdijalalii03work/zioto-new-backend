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

        $applied = [];
        $alreadyAssigned = 0;
        $notFound = 0;
        $eligible = 0;
        $errors = [];
        $progress = $this->output->createProgressBar($nationalCodes->count());
        $progress->setFormat(' %current%/%max% [%bar%] %percent:3s%%');
        $progress->start();

        foreach ($nationalCodes as $nationalCode) {
            try {
                $customerId = $rahkaran->findCustomerIdByNationalId($nationalCode);
                if ($customerId === null) {
                    $notFound++;

                    continue;
                }

                if ($rahkaran->hasCustomerSalesOffice($customerId, $salesOfficeId)) {
                    $alreadyAssigned++;

                    continue;
                }

                if ($this->option('apply')) {
                    $rahkaran->updateCustomerSalesOffices($customerId, [$salesOfficeId]);
                    $applied[] = $nationalCode;
                } else {
                    $eligible++;
                }
            } catch (Throwable $exception) {
                $errors[] = "{$nationalCode}: {$exception->getMessage()}";
            } finally {
                $progress->advance();
            }
        }

        $progress->finish();
        $this->newLine(2);
        $this->info('بررسی‌شده: '.$nationalCodes->count().' | اعمال‌شده: '.count($applied)." | از قبل موجود: {$alreadyAssigned} | مشتری پیدا‌نشده: {$notFound} | خطا: ".count($errors));

        if (! $this->option('apply')) {
            $this->info("واجد شرایط افزودن: {$eligible}");
            $this->info('پیش‌نمایش بود؛ برای افزودن مرکز فروش، گزینهٔ --apply را اضافه کنید.');
        }

        if ($applied !== []) {
            $this->info('کدهای ملی که مرکز فروش برای آن‌ها اضافه شد:');
            foreach ($applied as $nationalCode) {
                $this->line($nationalCode);
            }
        }

        foreach ($errors as $error) {
            $this->warn($error);
        }

        return $errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
