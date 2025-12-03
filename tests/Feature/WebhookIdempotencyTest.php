<?php
namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function webhook_with_same_idempotency_key_is_processed_once(): void
    {
        $product = Product::factory()->create([
            'stock' => 10,
            'price' => 99.99
        ]);

        // Create hold and order
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 1
        ]);

        $orderResponse = $this->postJson('/api/orders', [
            'hold_id' => $holdResponse->json('hold_id')
        ]);
        $orderId = $orderResponse->json('order_id');

        $idempotencyKey = 'test-webhook-' . uniqid();

        // Send webhook 3 times with same key
        for ($i = 0; $i < 3; $i++) {
            $response = $this->postJson('/api/payments/webhook', [
                'idempotency_key' => $idempotencyKey,
                'order_id' => $orderId,
                'payment_status' => 'success'
            ]);
            $response->assertStatus(200);
        }

        // Should only have 1 webhook event
        $this->assertEquals(1, WebhookEvent::where('idempotency_key', $idempotencyKey)->count());

        // Order should be paid
        $order = Order::find($orderId);
        $this->assertEquals('paid', $order->status);
    }

    /** @test */
    public function webhook_arriving_before_order_creation_is_handled(): void
    {
        $idempotencyKey = 'early-webhook-' . uniqid();
        $orderId = 999; // Non-existent order

        // Send webhook before order exists
        $response = $this->postJson('/api/payments/webhook', [
            'idempotency_key' => $idempotencyKey,
            'order_id' => $orderId,
            'payment_status' => 'success'
        ]);

        // Should accept the webhook
        $response->assertStatus(200);

        // Webhook event should be created
        $webhookEvent = WebhookEvent::where('idempotency_key', $idempotencyKey)->first();
        $this->assertNotNull($webhookEvent);
        $this->assertEquals('completed', $webhookEvent->processing_status);
    }

    /** @test */
    public function failed_payment_webhook_cancels_order_and_returns_stock(): void
    {
        $product = Product::factory()->create([
            'stock' => 10,
            'price' => 99.99
        ]);

        $initialStock = $product->stock;

        // Create hold and order
        $holdResponse = $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 3
        ]);

        $orderResponse = $this->postJson('/api/orders', [
            'hold_id' => $holdResponse->json('hold_id')
        ]);
        $orderId = $orderResponse->json('order_id');

        // Stock should be decremented
        $product->refresh();
        $this->assertEquals($initialStock - 3, $product->stock);

        // Send failed payment webhook
        $response = $this->postJson('/api/payments/webhook', [
            'idempotency_key' => 'failed-payment-' . uniqid(),
            'order_id' => $orderId,
            'payment_status' => 'failure'
        ]);
        $response->assertStatus(200);

        // Order should be cancelled
        $order = Order::find($orderId);
        $this->assertEquals('cancelled', $order->status);

        // Stock should be returned
        $product->refresh();
        $this->assertEquals($initialStock, $product->stock);
    }
}
