<?php
namespace Tests\Feature;

use App\Jobs\ReleaseExpiredHolds;
use App\Models\Hold;
use App\Models\Product;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HoldExpiryTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function expired_holds_release_availability(): void
    {
        $product = Product::factory()->create([
            'stock' => 10,
            'price' => 99.99
        ]);

        // Create a hold
        $response = $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 5
        ]);
        $response->assertStatus(201);

        // Check available stock is reduced
        $stockService = app(StockService::class);
        $available = $stockService->getAvailableStock($product->id);
        $this->assertEquals(5, $available);

        // Manually expire the hold
        $hold = Hold::find($response->json('hold_id'));
        $hold->update(['expires_at' => now()->subMinute()]);

        // Run expiry job
        ReleaseExpiredHolds::dispatchSync();

        // Clear cache and check availability is restored
        $stockService->invalidateStockCache($product->id);
        $available = $stockService->getAvailableStock($product->id);
        $this->assertEquals(10, $available);

        // Verify hold status
        $hold->refresh();
        $this->assertEquals('expired', $hold->status);
    }

    /** @test */
    public function expired_hold_cannot_be_used_for_order(): void
    {
        $product = Product::factory()->create([
            'stock' => 10,
            'price' => 99.99
        ]);

        $response = $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 5
        ]);
        $holdId = $response->json('hold_id');

        // Expire the hold
        $hold = Hold::find($holdId);
        $hold->update(['expires_at' => now()->subMinute()]);

        // Try to create order
        $response = $this->postJson('/api/orders', [
            'hold_id' => $holdId
        ]);

        $response->assertStatus(400);
        $response->assertJson([
            'error' => 'Failed to create order'
        ]);
    }
}


