<?php

namespace Tests\Unit;

use App\Services\InstallmentService;
use PHPUnit\Framework\TestCase;

class InstallmentServiceTest extends TestCase
{
    public function test_only_digipay_charges_thirteen_percent(): void
    {
        $this->assertSame(1300, InstallmentService::calculateFee(10000, 'digipay'));
        $this->assertSame(400, InstallmentService::calculateFee(10000, 'smartis'));
        $this->assertSame(400, InstallmentService::calculateFee(10000, 'kamanlend'));
        $this->assertSame(0, InstallmentService::calculateFee(-1, 'digipay'));
    }
}
