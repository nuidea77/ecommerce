<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    protected function makeProduct(int $stock = 5): Product
    {
        $category = Category::create(['name' => 'Test', 'slug' => 'test']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Hair dryer', 'slug' => 'hair-dryer', 'base_price' => 1000, 'allow_backorder' => true,
        ]);
        $product->variants()->create(['sku' => 'HD-1', 'color' => 'Black', 'price' => 1000, 'stock' => $stock]);

        return $product;
    }

    public function test_guest_can_add_to_cart_and_variant_options_are_returned(): void
    {
        $product = $this->makeProduct();
        $variant = $product->variants->first();

        $this->getJson('/api/products/hair-dryer')->assertOk()->assertJsonPath('product.variants.0.label', 'Black');

        $res = $this->postJson('/api/cart/items', ['variant_id' => $variant->id, 'quantity' => 2])->assertOk();
        $this->assertSame(2, $res->json('count'));
        $this->assertNotEmpty($res->json('token'));
    }

    public function test_customer_can_order_out_of_stock_item_as_backorder_and_pay_with_mock_qpay(): void
    {
        config(['qpay.mock' => true]);
        $product = $this->makeProduct(stock: 0);
        $variant = $product->variants->first();
        $user = User::create(['phone' => '99000001', 'name' => 'C', 'email' => 'c@x.mn', 'password' => 'password', 'role' => 'customer', 'is_verified' => true]);

        $this->as($user)->postJson('/api/cart/items', ['variant_id' => $variant->id, 'quantity' => 1])
            ->assertOk()->assertJsonPath('has_backorder', true);

        $res = $this->as($user)->postJson('/api/orders', [
            'recipient_name' => 'Сарнай', 'phone' => '99001122', 'province' => 'Улаанбаатар', 'district' => 'Хан-Уул', 'khoroo' => '15',
            'address' => 'Мишээл экспо, Beauty Studio', 'save_address' => true,
        ])->assertCreated();
        $this->assertSame(1, $user->addresses()->count());
        $this->assertSame('qpay', $res->json('order.payment_method'));
        $this->assertSame('awaiting_payment', $res->json('order.status'));

        $number = $res->json('order.order_number');
        $this->assertTrue($res->json('order.has_backorder'));
        $this->assertNotEmpty($res->json('payment.qr_text'));
        $this->assertSame(-1, $variant->fresh()->stock);

        $this->as($user)->getJson("/api/orders/{$number}/payment/check")->assertOk()->assertJsonPath('paid', false);
        $this->as($user)->postJson("/api/orders/{$number}/payment/simulate")->assertOk()->assertJsonPath('paid', true);
        $this->as($user)->getJson("/api/orders/{$number}")->assertOk()
            ->assertJsonPath('order.payment_status', 'paid')->assertJsonPath('order.status', 'confirmed');
    }

    public function test_awaiting_payment_order_can_be_paid_again_or_cancelled(): void
    {
        config(['qpay.mock' => true]);
        $product = $this->makeProduct(stock: 3);
        $variant = $product->variants->first();
        $user = User::create(['phone' => '99009999', 'name' => 'C', 'email' => 'c9@x.mn', 'password' => 'password', 'role' => 'customer', 'is_verified' => true]);

        $this->as($user)->postJson('/api/cart/items', ['variant_id' => $variant->id, 'quantity' => 2]);
        $number = $this->as($user)->postJson('/api/orders', [
            'recipient_name' => 'Сарнай', 'phone' => '99009999', 'province' => 'Улаанбаатар', 'district' => 'Хан-Уул', 'address' => 'Мишээл экспо',
        ])->assertCreated()->assertJsonPath('order.status', 'awaiting_payment')->json('order.order_number');
        $this->assertSame(1, $variant->fresh()->stock);

        // "Pay again" reuses the open invoice, then the order can still be cancelled which restores stock
        $this->as($user)->postJson("/api/orders/{$number}/payment/invoice")->assertOk()->assertJsonPath('paid', false);
        $this->as($user)->postJson("/api/orders/{$number}/cancel")->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->assertSame(3, $variant->fresh()->stock);
        $this->as($user)->postJson("/api/orders/{$number}/payment/invoice")->assertStatus(422);
    }

    public function test_admin_assigns_courier_and_courier_completes_delivery(): void
    {
        $product = $this->makeProduct();
        $variant = $product->variants->first();
        $admin = User::create(['phone' => '99000002', 'name' => 'A', 'email' => 'a@x.mn', 'password' => 'password', 'role' => 'admin']);
        $courier = User::create(['phone' => '99000003', 'name' => 'K', 'email' => 'k@x.mn', 'password' => 'password', 'role' => 'courier']);
        $user = User::create(['phone' => '99000004', 'name' => 'C', 'email' => 'c@x.mn', 'password' => 'password', 'role' => 'customer', 'is_verified' => true]);

        $this->as($user)->postJson('/api/cart/items', ['variant_id' => $variant->id, 'quantity' => 1]);
        $address = $user->addresses()->create(['recipient_name' => 'Болд', 'phone' => '99001122', 'province' => 'Дархан-Уул', 'district' => 'Дархан', 'khoroo' => '5', 'address' => 'Glam Salon', 'is_default' => true]);
        $orderRes = $this->as($user)->postJson('/api/orders', ['address_id' => $address->id])->assertCreated();
        $orderId = $orderRes->json('order.id');
        $this->assertSame('Дархан-Уул', $orderRes->json('order.shipping_city'));
        // an invalid province/district pair is rejected
        $this->as($user)->postJson('/api/orders', ['recipient_name' => 'Болд', 'phone' => '99001122', 'province' => 'Улаанбаатар', 'district' => 'Дархан', 'address' => 'x y z 12'])->assertStatus(422);

        $this->as($user)->getJson('/api/admin/orders')->assertForbidden();
        $this->as($admin)->patchJson("/api/admin/orders/{$orderId}/courier", ['courier_id' => $courier->id])
            ->assertOk()->assertJsonPath('order.delivery_status', 'assigned')->assertJsonPath('order.status', 'processing');

        $this->as($courier)->getJson('/api/courier/deliveries')->assertOk()->assertJsonPath('stats.assigned', 1);
        $this->as($courier)->patchJson("/api/courier/deliveries/{$orderId}/status", ['delivery_status' => 'picked_up'])->assertOk()->assertJsonPath('status', 'shipped');
        $this->as($courier)->patchJson("/api/courier/deliveries/{$orderId}/status", ['delivery_status' => 'delivered'])
            ->assertOk()->assertJsonPath('status', 'delivered')->assertJsonPath('payment_status', 'unpaid');
    }

    public function test_admin_tracks_backorder_item_status_and_customer_sees_it(): void
    {
        config(['qpay.mock' => true]);
        $product = $this->makeProduct(stock: 0);
        $variant = $product->variants->first();
        $user = User::create(['phone' => '99000011', 'name' => 'C', 'password' => 'password', 'role' => 'customer', 'is_verified' => true]);
        $admin = User::create(['phone' => '99000012', 'name' => 'A', 'password' => 'password', 'role' => 'admin']);

        $this->as($user)->postJson('/api/cart/items', ['variant_id' => $variant->id, 'quantity' => 2])->assertOk();
        $res = $this->as($user)->postJson('/api/orders', [
            'recipient_name' => 'Сарнай', 'phone' => '99001122', 'province' => 'Улаанбаатар', 'district' => 'Хан-Уул', 'khoroo' => '15', 'address' => 'Мишээл',
        ])->assertCreated();
        $number = $res->json('order.order_number');
        $orderId = $res->json('order.id');
        $itemId = $res->json('order.items.0.id');
        $this->assertSame('awaiting', $res->json('order.items.0.backorder_status'));
        $this->as($user)->postJson("/api/orders/{$number}/payment/simulate")->assertOk();

        // Customers cannot touch it; admin moves it to "ordered" with an ETA.
        $this->as($user)->patchJson("/api/admin/orders/{$orderId}/items/{$itemId}/backorder", ['backorder_status' => 'ordered'])->assertForbidden();
        $eta = now()->addDays(10)->toDateString();
        $this->as($admin)->patchJson("/api/admin/orders/{$orderId}/items/{$itemId}/backorder", ['backorder_status' => 'ordered', 'expected_at' => $eta, 'note' => 'Guangzhou нийлүүлэгч'])
            ->assertOk()->assertJsonPath('order.items.0.backorder_status', 'ordered')->assertJsonPath('order.items.0.expected_at', $eta)->assertJsonPath('order.status', 'confirmed');
        $this->as($admin)->patchJson("/api/admin/orders/{$orderId}/items/{$itemId}/backorder", ['backorder_status' => 'ordered', 'expected_at' => now()->subDay()->toDateString()])
            ->assertUnprocessable();
        $this->as($admin)->patchJson("/api/admin/orders/{$orderId}/items/{$itemId}/backorder", ['backorder_status' => 'nope'])->assertUnprocessable();

        $shown = $this->as($user)->getJson("/api/orders/{$number}")->assertOk();
        $this->assertSame('ordered', $shown->json('order.items.0.backorder_status'));
        $this->assertSame('Guangzhou нийлүүлэгч', $shown->json('order.items.0.backorder_note'));
        $this->assertContains('backorder_ordered', array_column($shown->json('order.histories'), 'status'));

        // Bulk update by variant: goods arrived → paid order auto-moves to processing.
        $this->as($admin)->patchJson('/api/admin/backorders/variant', ['product_variant_id' => $variant->id, 'backorder_status' => 'arrived'])
            ->assertOk()->assertJsonPath('updated', 1);
        $this->as($user)->getJson("/api/orders/{$number}")->assertOk()
            ->assertJsonPath('order.items.0.backorder_status', 'arrived')->assertJsonPath('order.items.0.expected_at', null)->assertJsonPath('order.status', 'processing');

        $dash = $this->as($admin)->getJson('/api/admin/dashboard')->assertOk();
        $this->assertSame([], $dash->json('backorder_items'));
    }
}
