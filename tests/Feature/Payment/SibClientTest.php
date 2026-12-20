<?php

namespace Tests\Feature\Payment;

use App\Payment\Drivers\Sib\SibClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use UnexpectedValueException;

class SibClientTest extends TestCase
{
    public function test_it_requests_a_hosted_payment(): void
    {
        Http::fake(['https://sib.test/webservice/request' => Http::response([
            'result' => true,
            'data' => ['paymentUrl' => 'https://sib.test/pay', 'paymentToken' => 'session'],
        ])]);

        $client = new SibClient('https://sib.test', 'credential', 'merchant');

        $this->assertSame('session', $client->requestPayment('order-attempt', 1000, 'https://shop.test/return')['paymentToken']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request['productId'] === 'order-attempt'
            && $request['token'] === 'credential'
            && $request['amount'] === 1000);
    }

    public function test_it_confirms_only_a_matching_receipt(): void
    {
        Http::fake(['https://sib.test/webservice/check' => Http::response([
            'result' => true,
            'data' => ['paymentToken' => 'session', 'productid' => 'attempt', 'Status' => 1,
                'Amount' => 1000, 'Transaction' => 42, 'Rnn' => '000123'],
        ])]);

        $client = new SibClient('https://sib.test', 'credential', 'merchant');

        $this->assertSame(['amount' => 1000, 'transaction' => 42, 'reference' => '000123'], $client->checkPayment('attempt', 'session', 1000));
        Http::assertSent(fn (Request $request): bool => $request['Token'] === 'credential' && $request['productid'] === 'attempt');

        $this->expectException(UnexpectedValueException::class);
        $client->checkPayment('attempt', 'session', 2000);
    }

    public function test_non_success_status_does_not_confirm_a_payment(): void
    {
        Http::fake(['https://sib.test/webservice/check' => Http::response([
            'result' => true,
            'data' => ['paymentToken' => 'session', 'productid' => 'attempt', 'Status' => 0],
        ])]);

        $client = new SibClient('https://sib.test', 'credential', 'merchant');

        $this->assertNull($client->checkPayment('attempt', 'session', 1000));
    }
}
