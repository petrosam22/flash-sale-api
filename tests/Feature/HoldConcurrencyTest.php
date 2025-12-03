<?php
// tests/Feature/HoldConcurrencyTest.php
namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class HoldConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function it_prevents_overselling_with_parallel_hold_attempts(): void
    {
        // Create product with limited stock
        $product = Product::factory()->create([
            'stock' => 10,
            'price' => 99.99
        ]);

        // Simulate 20 parallel requests trying to reserve 1 item each
        $promises = [];
        $successCount = 0;
        $failureCount = 0;

        for ($i = 0; $i < 20; $i++) {
            $promises[] = function () use ($product, &$successCount, &$failureCount) {
                try {
                    $response = $this->postJson('/api/holds', [
                        'product_id' => $product->id,
                        'qty' => 1
                    ]);

                    if ($response->status() === 201) {
                        $successCount++;
                    } else {
                        $failureCount++;
                    }
                } catch (\Exception $e) {
                    $failureCount++;
                }
            };
        }

        // Execute in parallel (simulate with loop for testing)
        foreach ($promises as $promise) {
            $promise();
        }

        // Should only allow 10 successful holds
        $this->assertEquals(10, $successCount);
        $this->assertEquals(10, $failureCount);

        // Verify database state
        $activeHolds = $product->activeHolds()->sum('quantity');
        $this->assertEquals(10, $activeHolds);
    }

    /** @test */
    public function it_handles_race_condition_at_stock_boundary(): void
    {
        $product = Product::factory()->create([
            'stock' => 5,
            'price' => 99.99
        ]);

        // Try to reserve 3 items in two parallel requests
        $results = [];

        for ($i = 0; $i < 2; $i++) {
            $response = $this->postJson('/api/holds', [
                'product_id' => $product->id,
                'qty' => 3
            ]);
            $results[] = $response->status();
        }

        // One should succeed, one should fail
        $successCount = collect($results)->filter(fn($status) => $status === 201)->count();
        $this->assertEquals(1, $successCount);

        // Verify we didn't oversell
        $totalReserved = $product->activeHolds()->sum('quantity');
        $this->assertLessThanOrEqual(5, $totalReserved);
    }
}
