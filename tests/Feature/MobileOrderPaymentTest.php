<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Support\VinmarkPayOS;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PayOS\Models\V2\PaymentRequests\CreatePaymentLinkResponse;
use PayOS\Models\V2\PaymentRequests\PaymentLink;
use PayOS\Models\V2\PaymentRequests\PaymentLinkStatus;
use PayOS\PayOS;
use PayOS\Resources\V2\PaymentRequests\PaymentRequests;
use Tests\TestCase;

class MobileOrderPaymentTest extends TestCase
{
    private const ORDERS = '/api/mobile/orders';
    private const WEBHOOK = '/api/payments/payos/webhook';
    private const CHECKSUM = 'test-checksum';
    private const QR = '00020101021238570010A000000727012700069704220113113366668888020899998888530370454061000005802VN62230819THANH TOAN DON HANG6304BE36';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'services.admin_push.public_key' => null,
            'services.payos' => ['enabled' => true, 'client_id' => 'test-client', 'api_key' => 'test-api', 'checksum_key' => self::CHECKSUM],
        ]);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    public function test_retry_of_cod_order_returns_same_order_and_leaves_payment_pending(): void
    {
        $token = $this->customer('buyer');
        $body = $this->orderBody('cash');
        $this->putJson('/api/mobile/cart', ['mode' => 'set', 'items' => [['id' => 1, 'quantity' => 2]]], $token)->assertOk();
        $first = $this->postJson(self::ORDERS, $body, $token)->assertOk()->json();
        $this->postJson(self::ORDERS, $body, $token)->assertOk()->assertExactJson($first);
        $this->assertSame(26000, (int) $first['totalPrice']);
        $this->assertSame('pending', $first['paymentStatus']);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseHas('products', ['id' => 1, 'stock' => 3]);
        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_rejected_checkout_preserves_cart(): void
    {
        $token = $this->customer('buyer');
        $body = $this->orderBody('cash');
        $body['items'][0]['price'] = 1;
        $this->putJson('/api/mobile/cart', ['mode' => 'set', 'items' => [['id' => 1, 'quantity' => 2]]], $token)->assertOk();
        $this->postJson(self::ORDERS, $body, $token)->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('cart_items', ['user_id' => 1, 'product_id' => 1, 'quantity' => 2]);
        $this->assertDatabaseHas('products', ['id' => 1, 'stock' => 5]);
    }

    public function test_qr_expiry_renewal_and_delayed_verified_webhook_are_bound_to_one_order(): void
    {
        $token = $this->customer('buyer');
        $other = $this->customer('other');
        $body = $this->orderBody('payos') + ['native_transfer' => true];
        $client = VinmarkPayOS::makeClient();
        $links = \Mockery::mock(PaymentRequests::class);
        $client->paymentRequests = $links;
        $this->app->instance(PayOS::class, $client);
        $created = 0;
        $links->shouldReceive('create')->twice()->andReturnUsing(function ($request) use (&$created) {
            $this->assertNotNull($request->expiredAt);
            $id = 'test-link-' . ++$created;
            return new CreatePaymentLinkResponse(
                '970422', '0123456789', 'VINMARK TEST', $request->amount, $request->description,
                $request->orderCode, 'VND', $id, PaymentLinkStatus::PENDING,
                'https://pay.payos.vn/web/' . $id, self::QR, $request->expiredAt
            );
        });

        $id = $this->postJson(self::ORDERS, $body, $token)->assertOk()->json('id');
        $old = Payment::where('order_id', $id)->firstOrFail();
        $payment = self::ORDERS . "/$id/payment";
        $this->getJson($payment, $other)->assertNotFound();
        $this->getJson($payment)->assertUnauthorized();
        $this->getJson($payment, $token)->assertOk()->assertJsonPath('paymentStatus', 'pending')
            ->assertJsonPath('transfer.qrCode', self::QR)
            ->assertJsonPath('transfer.accountNumber', '0123456789')
            ->assertJsonPath('canRenew', false);

        $this->travel(16)->minutes();
        $this->getJson($payment, $token)->assertOk()->assertJsonPath('paymentStatus', 'expired')
            ->assertJsonPath('transfer', null)->assertJsonPath('canRenew', true);
        $links->shouldReceive('get')->once()->with($old->payos_link_id)->andReturn(new PaymentLink(
            $old->payos_link_id, (int) $old->payos_order_code, 26000, 0, 26000, PaymentLinkStatus::EXPIRED,
            now()->toIso8601String(), []
        ));
        $this->postJson($payment . '/renew', [], $token)->assertOk()->assertJsonPath('paymentStatus', 'pending');
        $this->postJson($payment . '/renew', [], $token)->assertOk()->assertJsonPath('canRenew', false);
        $new = $old->fresh();
        $this->assertNotSame($old->payos_link_id, $new->payos_link_id);
        $this->postJson(self::ORDERS, $body, $token)->assertOk()->assertJsonPath('id', $id);
        $this->assertDatabaseCount('orders', 1);

        $this->webhook($old, 26000, 'OLD-TRANSFER')->assertOk();
        $this->webhook($new, 25999, 'WRONG-AMOUNT')->assertOk();
        $this->getJson($payment, $token)->assertOk()->assertJsonPath('paymentStatus', 'pending');
        $this->webhook($new, 26000, 'VALID-TRANSFER')->assertOk();
        $this->webhook($new, 26000, 'DUPLICATE')->assertOk();
        $this->assertDatabaseHas('payments', ['order_id' => $id, 'status' => 'completed', 'transaction_id' => 'VALID-TRANSFER']);
        $this->getJson($payment, $token)->assertOk()->assertJsonPath('paymentStatus', 'completed')
            ->assertJsonPath('transfer', null)->assertJsonPath('canRenew', false);
    }

    public function test_paid_provider_link_cannot_be_replaced_while_waiting_for_webhook(): void
    {
        $token = $this->customer('buyer');
        $id = DB::table('orders')->insertGetId([
            'user_id' => 1, 'shipping_address_id' => 1, 'total_price' => 26000, 'status' => 'pending',
        ]);
        DB::table('payments')->insert([
            'order_id' => $id, 'payment_method' => 'payos', 'status' => 'pending', 'amount' => 26000,
            'payos_order_code' => 123456789, 'payos_link_id' => 'old-link',
        ]);
        $client = VinmarkPayOS::makeClient();
        $links = \Mockery::mock(PaymentRequests::class);
        $links->shouldReceive('get')->once()->with('old-link')->andReturn(new PaymentLink(
            'old-link', 123456789, 26000, 26000, 0, PaymentLinkStatus::PAID, now()->toIso8601String(), []
        ));
        $links->shouldNotReceive('create');
        $client->paymentRequests = $links;
        $this->app->instance(PayOS::class, $client);

        $this->postJson(self::ORDERS . "/$id/payment/renew", [], $token)->assertUnprocessable();
        $this->assertDatabaseHas('payments', ['order_id' => $id, 'payos_link_id' => 'old-link', 'status' => 'pending']);
    }

    private function customer(string $name): array
    {
        $role = DB::table('roles')->value('id') ?? DB::table('roles')->insertGetId(['name' => 'customer']);
        $email = "$name@example.test";
        $id = DB::table('users')->insertGetId([
            'name' => $name, 'email' => $email, 'password' => Hash::make('test-password'), 'status' => 'active', 'role_id' => $role,
        ]);
        DB::table('shipping_addresses')->insert([
            'user_id' => $id, 'full_name' => $name, 'phone' => '0900000000', 'address' => 'Test',
            'city' => 'Test', 'default' => true,
        ]);
        $token = $this->postJson('/api/mobile/login', ['email' => $email, 'password' => 'test-password'])->assertOk()->json('token');
        return ['Authorization' => 'Bearer ' . $token];
    }

    public function test_promotions_apply_once_and_preserve_paid_and_gift_stock(): void
    {
        $token = $this->customer('buyer');
        $body = $this->orderBody('cash');
        $id = $body['items'][0]['id'];
        \App\Models\Promotion::create(['name' => 'Giảm Bí đỏ', 'type' => 'percent', 'product_id' => $id,
            'enabled' => true, 'percent' => 20]);
        \App\Models\Promotion::create(['name' => 'Quà Bí đỏ', 'type' => 'gift', 'product_id' => $id,
            'gift_product_id' => $id, 'enabled' => true, 'buy_quantity' => 1, 'gift_quantity' => 2]);
        $voucher = \App\Models\Promotion::create(['name' => 'Mã thử', 'type' => 'voucher', 'code' => 'TEST10',
            'enabled' => true, 'percent' => 10, 'min_total' => 20000, 'usage_limit' => 1]);

        $this->getJson("/api/products/$id")->assertOk()->assertJsonPath('offerDescription', 'MUA 1 TẶNG 2')
            ->assertJsonPath('salePrice', 10400);
        $input = ['items' => $body['items'], 'coupon_code' => 'test10'];
        $this->postJson('/api/mobile/promotions/quote', ['items' => [['id' => $id, 'quantity' => 1]],
            'coupon_code' => 'TEST10'], $token)->assertUnprocessable();
        $quote = $this->postJson('/api/mobile/promotions/quote', $input, $token)->assertOk()
            ->assertJsonPath('rows.1.gift', true)->assertJsonPath('rows.1.quantity', 2)
            ->assertJsonPath('unavailableGifts', true)->assertJsonPath('total', 18720)->json();
        $body['items'][0]['price'] = 10400;
        $body += ['promotion_signature' => str_repeat('0', 64), 'coupon_code' => 'test10'];
        $this->postJson(self::ORDERS, $body, $token)->assertUnprocessable();
        $this->assertSame(0, (int) $voucher->fresh()->used);

        $body['promotion_signature'] = $quote['signature'];
        $order = $this->postJson(self::ORDERS, $body, $token)->assertOk()->assertJsonPath('totalPrice', 18720)->json('id');
        $this->postJson(self::ORDERS, $body, $token)->assertOk()->assertJsonPath('id', $order);
        $this->assertSame(1, (int) $voucher->fresh()->used);
        $this->assertDatabaseHas('order_items', ['order_id' => $order, 'quantity' => 2, 'price' => 0, 'is_gift' => true]);
        $this->assertDatabaseHas('products', ['id' => $id, 'stock' => 1]);
        $this->postJson(self::ORDERS . "/$order/cancel", [], $token)->assertOk();
        $this->assertDatabaseHas('products', ['id' => $id, 'stock' => 5]);
        $this->postJson('/api/mobile/promotions/quote', $input, $token)->assertUnprocessable();
    }

    private function orderBody(string $method): array
    {
        $category = DB::table('categories')->insertGetId(['name' => 'Rau củ', 'slug' => 'rau-cu']);
        $product = DB::table('products')->insertGetId([
            'category_id' => $category, 'name' => 'Bí đỏ', 'slug' => 'bi-do', 'price' => 13000, 'stock' => 5,
        ]);
        return [
            'request_id' => (string) Str::uuid(), 'payment_method' => $method, 'shipping_address_id' => 1,
            'items' => [['id' => $product, 'quantity' => 2, 'price' => 13000]],
        ];
    }

    private function webhook(Payment $payment, int $amount, string $reference): \Illuminate\Testing\TestResponse
    {
        $data = [
            'orderCode' => (int) $payment->payos_order_code, 'amount' => $amount, 'description' => 'TEST',
            'accountNumber' => '0123456789', 'reference' => $reference, 'transactionDateTime' => '2026-12-05 14:00:00',
            'currency' => 'VND', 'paymentLinkId' => $payment->payos_link_id, 'code' => '00', 'desc' => 'Success',
        ];
        $signature = VinmarkPayOS::client()->getCrypto()->createSignatureFromObj($data, self::CHECKSUM);
        return $this->postJson(self::WEBHOOK, ['data' => $data, 'signature' => $signature]);
    }
}
