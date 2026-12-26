<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RahkaranService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Tests\TestCase;

class RahkaranSyncUsersSalesOfficeOneTest extends TestCase
{
    use RefreshDatabase;

    public function test_apply_reports_only_successfully_updated_codes(): void
    {
        foreach (['0011111111', '0022222222', '0033333333', '0044444444'] as $code) {
            User::factory()->create(['national_code' => $code]);
        }

        $service = $this->mock(RahkaranService::class);
        $service->shouldReceive('findCustomerIdByNationalId')->andReturnUsing(fn (string $code): ?int => match ($code) {
            '0011111111' => 1,
            '0022222222' => 2,
            '0033333333' => null,
            default => 4,
        });
        $service->shouldReceive('hasCustomerSalesOffice')->andReturnUsing(fn (int $id): bool => $id === 2);
        $service->shouldReceive('updateCustomerSalesOffices')->with(1, [1])->once();
        $service->shouldReceive('updateCustomerSalesOffices')->with(4, [1])->once()->andThrow(new RuntimeException('failed'));

        $this->assertSame(1, Artisan::call('rahkaran:sync-users-sales-office-one', ['--apply' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('بررسی‌شده: 4 | اعمال‌شده: 1 | از قبل موجود: 1 | مشتری پیدا‌نشده: 1 | خطا: 1', $output);
        $this->assertStringContainsString("کدهای ملی که مرکز فروش برای آن‌ها اضافه شد:\n0011111111", $output);
        $this->assertStringNotContainsString('0022222222', $output);
        $this->assertStringNotContainsString('0033333333', $output);
    }

    public function test_preview_does_not_update_customers(): void
    {
        User::factory()->create(['national_code' => '0011111111']);
        $service = $this->mock(RahkaranService::class);
        $service->shouldReceive('findCustomerIdByNationalId')->once()->andReturn(1);
        $service->shouldReceive('hasCustomerSalesOffice')->once()->andReturn(false);
        $service->shouldNotReceive('updateCustomerSalesOffices');

        $this->assertSame(0, Artisan::call('rahkaran:sync-users-sales-office-one'));
        $this->assertStringContainsString('واجد شرایط افزودن: 1', Artisan::output());
        $this->assertStringNotContainsString('0011111111', Artisan::output());
    }
}
