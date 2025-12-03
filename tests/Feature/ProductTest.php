<?php
namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function it_returns_product_with_available_stock(): void
    {
        $product = Product::factory()->create([
            'name' => 'Test Product',
            'price' => 99.99,
            'stock' => 50
        ]);

        $response = $this->getJson("/api/products/{$product->id}");

        $response->assertStatus(200);
        $response->assertJson([
            'id' => $product->id,
            'name' => 'Test Product',
            'price' => '99.99',
            'stock' => 50,
            'available_stock' => 50
        ]);
    }

    /** @test */
    public function available_stock_reflects_active_holds(): void
    {
        $product = Product::factory()->create([
            'stock' => 50,
            'price' => 99.99
        ]);

        // Create some holds
        $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 10
        ]);

        $this->postJson('/api/holds', [
            'product_id' => $product->id,
            'qty' => 5
        ]);

        $response = $this->getJson("/api/products/{$product->id}");

        $response->assertStatus(200);
        $response->assertJson([
            'stock' => 50,
            'available_stock' => 35 // 50 - 10 - 5
        ]);
    }
}
