<?php
// app/Services/StockService.php
namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StockService
{
    private const CACHE_TTL = 300; // 5 minutes
    private const MAX_RETRIES = 3;

    public function getAvailableStock(int $productId): int
    {
        $cacheKey = $this->stockCacheKey($productId);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($productId) {
            return $this->calculateAvailableStock($productId);
        });
    }

    public function calculateAvailableStock(int $productId): int
    {
        $product = Product::findOrFail($productId);

        // Get total reserved by active holds
        $reserved = DB::table('holds')
            ->where('product_id', $productId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->sum('quantity');

        return max(0, $product->stock - $reserved);
    }

    public function invalidateStockCache(int $productId): void
    {
        Cache::forget($this->stockCacheKey($productId));
        Log::info('Stock cache invalidated', ['product_id' => $productId]);
    }

    private function stockCacheKey(int $productId): string
    {
        return "product.{$productId}.available_stock";
    }

    public function decrementStock(Product $product, int $quantity): void
    {

        /** @var int $attempts */
$attempts = 0;
         while ($attempts < self::MAX_RETRIES) {
            try {
                DB::transaction(function () use ($product, $quantity) {
                    // Pessimistic lock to prevent race conditions
                    $lockedProduct = Product::where('id', $product->id)
                        ->lockForUpdate()
                        ->first();

                    if ($lockedProduct->stock < $quantity) {
                        throw new \Exception('Insufficient stock');
                    }

                    $lockedProduct->decrement('stock', $quantity);

                    Log::info('Stock decremented', [
                        'product_id' => $product->id,
                        'quantity' => $quantity,
                        'new_stock' => $lockedProduct->fresh()->stock
                    ]);
                });

                $this->invalidateStockCache($product->id);
                return;

            } catch (\Illuminate\Database\QueryException $e) {
                 if ($e->getCode() == 40001 || str_contains($e->getMessage(), 'Deadlock')) {
                    $attempts++;
                    Log::warning('Deadlock detected, retrying', [
                        'attempt' => $attempts,
                        'product_id' => $product->id
                    ]);

                    if ($attempts >= self::MAX_RETRIES) {
                        throw new \Exception('Failed to decrement stock after retries');
                    }

                    usleep(rand(10000, 50000)); // 10-50ms random delay
                    continue;
                }
                throw $e;
            }
        }
    }

    public function incrementStock(Product $product, int $quantity): void
    {
        $attempts = 0;

        while ($attempts < self::MAX_RETRIES) {
            try {
                DB::transaction(function () use ($product, $quantity) {
                    $lockedProduct = Product::where('id', $product->id)
                        ->lockForUpdate()
                        ->first();

                    $lockedProduct->increment('stock', $quantity);

                    Log::info('Stock incremented', [
                        'product_id' => $product->id,
                        'quantity' => $quantity,
                        'new_stock' => $lockedProduct->fresh()->stock
                    ]);
                });

                $this->invalidateStockCache($product->id);
                return;

            } catch (\Illuminate\Database\QueryException $e) {
                if ($e->getCode() == 40001 || str_contains($e->getMessage(), 'Deadlock')) {
                    $attempts++;
                    if ($attempts >= self::MAX_RETRIES) {
                        throw new \Exception('Failed to increment stock after retries');
                    }
                    usleep(rand(10000, 50000));
                    continue;
                }
                throw $e;
            }
        }
    }
}
