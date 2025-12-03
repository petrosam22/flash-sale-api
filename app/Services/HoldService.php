<?php
namespace App\Services;

use App\Models\Hold;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HoldService
{
    private const HOLD_DURATION_MINUTES = 2;
    private const MAX_RETRIES = 3;

    public function __construct(
        private StockService $stockService
    ) {}

    public function createHold(int $productId, int $quantity): Hold
    {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Quantity must be positive');
        }

        $attempts = 0;

        while ($attempts < self::MAX_RETRIES) {
            try {
                return DB::transaction(function () use ($productId, $quantity) {
                    // Lock the product row
                    $product = Product::where('id', $productId)
                        ->lockForUpdate()
                        ->firstOrFail();

                    // Check available stock
                    $available = $this->stockService->calculateAvailableStock($productId);

                    if ($available < $quantity) {
                        throw new \Exception("Insufficient stock. Available: {$available}, Requested: {$quantity}");
                    }

                    // Create hold
                    $hold = Hold::create([
                        'product_id' => $productId,
                        'quantity' => $quantity,
                        'status' => 'active',
                        'expires_at' => now()->addMinutes(self::HOLD_DURATION_MINUTES),
                    ]);

                    $this->stockService->invalidateStockCache($productId);

                    Log::info('Hold created', [
                        'hold_id' => $hold->id,
                        'product_id' => $productId,
                        'quantity' => $quantity,
                        'expires_at' => $hold->expires_at
                    ]);

                    return $hold;
                });

            } catch (\Illuminate\Database\QueryException $e) {
                if ($e->getCode() == 40001 || str_contains($e->getMessage(), 'Deadlock')) {
                    $attempts++;
                    Log::warning('Deadlock on hold creation', ['attempt' => $attempts]);

                    if ($attempts >= self::MAX_RETRIES) {
                        throw new \Exception('Failed to create hold after retries');
                    }

                    usleep(rand(10000, 50000));
                    continue;
                }
                throw $e;
            }
        }

        throw new \Exception('Unexpected error creating hold');
    }

    public function releaseHold(Hold $hold): void
    {
        if ($hold->status !== 'active') {
            return;
        }

        DB::transaction(function () use ($hold) {
            $hold->update(['status' => 'expired']);
            $this->stockService->invalidateStockCache($hold->product_id);

            Log::info('Hold released', [
                'hold_id' => $hold->id,
                'product_id' => $hold->product_id,
                'quantity' => $hold->quantity
            ]);
        });
    }

    public function consumeHold(Hold $hold): void
    {
        DB::transaction(function () use ($hold) {
            $hold->update(['status' => 'consumed']);

            Log::info('Hold consumed', [
                'hold_id' => $hold->id,
                'product_id' => $hold->product_id
            ]);
        });
    }

    public function releaseExpiredHolds(): int
    {
        $expiredHolds = Hold::where('status', 'active')
            ->where('expires_at', '<=', now())
            ->get();

        $count = 0;
        foreach ($expiredHolds as $hold) {
            $this->releaseHold($hold);
            $count++;
        }

        if ($count > 0) {
            Log::info('Expired holds released', ['count' => $count]);
        }

        return $count;
    }
}
