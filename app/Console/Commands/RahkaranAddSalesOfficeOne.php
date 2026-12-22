<?php

namespace App\Console\Commands;

use App\Services\RahkaranService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Order\Models\Order;
use Throwable;

#[Signature('rahkaran:add-sales-office-one {--apply : افزودن مرکز فروش ۱ به مشتریان} {--national-code= : محدود کردن اجرا به کد ملی مشخص} {--only-if-sales-office= : فقط مشتریان دارای این مرکز فروش} {--limit= : محدود کردن تعداد برای اجرای آزمایشی}')]
#[Description('افزودن مرکز فروش ۱ به مشتریان ثبت‌شده در سفارش‌های سایت')]
class RahkaranAddSalesOfficeOne extends Command
{
    public function handle(RahkaranService $rahkaran): int
    {
        $orders = Order::withoutTenantScope()
            ->whereNotNull('rahkaran_customer_id')
            ->with('user:id,national_code')
            ->get(['id', 'rahkaran_customer_id', 'user_id', 'notes']);
        $nationalCode = trim((string) $this->option('national-code'));
        if ($nationalCode !== '') {
            $orders = $orders->filter(function (Order $order) use ($nationalCode): bool {
                $notes = json_decode((string) $order->notes, true);

                return (string) $order->user?->national_code === $nationalCode
                    || (string) data_get($notes, 'customer_national_code') === $nationalCode;
            });
        }
        $customerIds = $orders
            ->pluck('rahkaran_customer_id')
            ->unique()
            ->sort()
            ->map(fn ($id): int => (int) $id)
            ->all();
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit !== false) {
            $customerIds = array_slice($customerIds, 0, $limit);
        }

        if (! $this->option('apply')) {
            $this->info('پیش‌نمایش: '.count($customerIds).' مشتری دارای سفارش راهکاران پیدا شد.');
            $this->info('برای اعمال تغییر، گزینهٔ --apply را اضافه کنید.');

            return self::SUCCESS;
        }

        $updated = 0;
        $failed = 0;
        $onlyIfSalesOffice = filter_var($this->option('only-if-sales-office'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        foreach ($customerIds as $customerId) {
            try {
                if ($onlyIfSalesOffice !== false && (! $rahkaran->hasCustomerSalesOffice($customerId, $onlyIfSalesOffice)
                    || $rahkaran->hasCustomerSalesOffice($customerId, 1))) {
                    $this->line("مشتری {$customerId}: با شرط انتخابی مطابقت ندارد.");

                    continue;
                }

                if (! $this->option('apply')) {
                    $this->line("مشتری {$customerId}: واجد شرایط افزودن مرکز فروش ۱.");

                    continue;
                }

                $rahkaran->updateCustomerSalesOffices($customerId, [1]);
                $updated++;
                $this->line("مشتری {$customerId}: بررسی شد.");
            } catch (Throwable $exception) {
                $failed++;
                $this->warn("مشتری {$customerId}: ناموفق — {$exception->getMessage()}");
            }
        }

        $this->info($this->option('apply')
            ? "موفق: {$updated}، ناموفق: {$failed}"
            : 'پیش‌نمایش کامل شد؛ برای اعمال گزینهٔ --apply را اضافه کنید.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
