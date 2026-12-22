<?php

namespace App\Console\Commands;

use App\Services\RahkaranService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

#[Signature('rahkaran:customers-with-office-four {--apply : افزودن مرکز فروش ۱ به مشتریان واجدشرایط} {--file=rahkaran-office-four-candidates.txt : نام فایل شناسه‌های واجدشرایط}')]
#[Description('یافتن مشتریان راهکاران دارای مرکز فروش ۴ و فاقد مرکز ۱')]
class RahkaranListCustomersWithOfficeFour extends Command
{
    public function handle(RahkaranService $rahkaran): int
    {
        try {
            $customers = $rahkaran->getAllCustomers();
            $candidateIds = [];
            foreach ($customers as $customer) {
                $customerId = (int) ($customer['id'] ?? $customer['ID'] ?? 0);
                if ($customerId <= 0) {
                    continue;
                }

                if ($rahkaran->hasCustomerSalesOffice($customerId, 4)
                    && ! $rahkaran->hasCustomerSalesOffice($customerId, 1)) {
                    $candidateIds[] = $customerId;
                }
            }

            $candidateIds = array_values(array_unique($candidateIds));
            sort($candidateIds);
            $file = basename((string) $this->option('file'));
            Storage::disk('local')->put($file, implode(PHP_EOL, $candidateIds).($candidateIds === [] ? '' : PHP_EOL));
            $this->info(count($candidateIds).' شناسه در storage/app/'.$file.' ذخیره شد.');

            if (! $this->option('apply')) {
                $this->info('پیش‌نمایش است؛ برای افزودن مرکز ۱ گزینهٔ --apply را وارد کنید.');

                return self::SUCCESS;
            }

            $updated = 0;
            $failed = 0;
            foreach ($candidateIds as $customerId) {
                try {
                    $rahkaran->updateCustomerSalesOffices($customerId, [1]);
                    $updated++;
                } catch (Throwable $exception) {
                    $failed++;
                    $this->warn("مشتری {$customerId}: {$exception->getMessage()}");
                }
            }
            $this->info("موفق: {$updated}، ناموفق: {$failed}");

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
