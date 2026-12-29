<?php

namespace Tests\Feature\Observers;

use App\Models\User;
use App\Models\UserAddress;
use App\Observers\HesabfaObserver;
use App\Services\HesabfaService;
use Modules\Order\Models\Order;
use Tests\TestCase;

class HesabfaContactSnapshotTest extends TestCase
{
    private function orderWithSnapshot(?string $snapshot): Order
    {
        $user = new User;
        $user->national_code = '1234567890';
        $address = new UserAddress;
        $address->address_line = 'آدرس فعلی';
        $address->setRelation('province', null);
        $address->setRelation('city', null);

        $order = new Order;
        $order->shipping_address_snapshot = $snapshot;
        $order->setRelation('user', $user);
        $order->setRelation('address', $address);

        return $order;
    }

    private function syncContact(HesabfaService $service, Order $order): array
    {
        return (new \ReflectionMethod(HesabfaObserver::class, 'syncContact'))
            ->invoke(new HesabfaObserver($service), $order);
    }

    public function test_retries_with_snapshot_on_address_length_error(): void
    {
        $order = $this->orderWithSnapshot(json_encode([
            'address' => 'آدرس زمان سفارش',
            'province' => 'تهران',
            'city' => 'تهران',
            'postal_code' => '1234567890',
        ]));
        $service = $this->createMock(HesabfaService::class);
        $service->method('findContactByNationalCode')->willReturn(null);
        $addresses = [];
        $service->expects($this->exactly(2))->method('saveContact')
            ->willReturnCallback(function (array $contact) use (&$addresses): array {
                $addresses[] = $contact['Address'];

                return count($addresses) === 1
                    ? ['success' => false, 'error' => 'Address-Must-Be-Less-Than-250-Chars']
                    : ['success' => true, 'data' => ['Result' => ['Code' => 'C1']]];
            });

        $result = $this->syncContact($service, $order);

        $this->assertSame(['آدرس فعلی', 'آدرس زمان سفارش'], $addresses);
        $this->assertSame(['success' => true, 'contact_code' => 'C1'], $result);
    }

    public function test_does_not_retry_other_errors_or_missing_snapshot(): void
    {
        foreach ([
            ['Other error', json_encode(['address' => 'آدرس زمان سفارش'])],
            ['Address-Must-Be-Less-Than-250-Chars', null],
        ] as [$error, $snapshot]) {
            $service = $this->createMock(HesabfaService::class);
            $service->method('findContactByNationalCode')->willReturn(null);
            $service->expects($this->once())->method('saveContact')
                ->willReturn(['success' => false, 'error' => $error]);

            $order = $this->orderWithSnapshot($snapshot);
            $order->address->address_line = null;
            $result = $this->syncContact($service, $order);

            $this->assertFalse($result['success']);
            $this->assertStringContainsString($error, $result['message']);
        }
    }

    public function test_retries_legacy_order_without_snapshot_using_address_line(): void
    {
        $order = $this->orderWithSnapshot(null);
        $order->address->district = str_repeat('الف', 90);
        $service = $this->createMock(HesabfaService::class);
        $service->method('findContactByNationalCode')->willReturn(null);
        $addresses = [];
        $service->expects($this->exactly(2))->method('saveContact')
            ->willReturnCallback(function (array $contact) use (&$addresses): array {
                $addresses[] = $contact['Address'];

                return count($addresses) === 1
                    ? ['success' => false, 'error' => 'Address-Must-Be-Less-Than-250-Chars']
                    : ['success' => true, 'data' => ['Result' => ['Code' => 'C1']]];
            });

        $result = $this->syncContact($service, $order);

        $this->assertSame('آدرس فعلی', $addresses[1]);
        $this->assertGreaterThanOrEqual(250, mb_strlen($addresses[0]));
        $this->assertTrue($result['success']);
    }

    public function test_retries_with_plain_text_snapshot(): void
    {
        $service = $this->createMock(HesabfaService::class);
        $service->method('findContactByNationalCode')->willReturn(null);
        $addresses = [];
        $service->expects($this->exactly(2))->method('saveContact')
            ->willReturnCallback(function (array $contact) use (&$addresses): array {
                $addresses[] = $contact['Address'];

                return count($addresses) === 1
                    ? ['success' => false, 'error' => 'Address-Must-Be-Less-Than-250-Chars']
                    : ['success' => true, 'data' => ['Result' => ['Code' => 'C1']]];
            });

        $result = $this->syncContact($service, $this->orderWithSnapshot('آدرس سفارش'));

        $this->assertSame(['آدرس فعلی', 'آدرس سفارش'], $addresses);
        $this->assertTrue($result['success']);
    }
}
