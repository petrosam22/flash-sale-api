<?php
// app/Services/OrderService.php
namespace App\Services;

use App\Models\Hold;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderService
{
    private const MAX_RETRIES = 3;

    public function __construct(
        private HoldService $holdService,
        private StockService $stockService
    ) {}

    public function createOrderFromHold(int $holdId): Order
    {
        $attempts = 0;

        while ($attempts < self::MAX_RETRIES) {
            try {
                return DB::transaction(function () use ($holdId) {
                    // Lock the hold
                    $hold = Hold::where('id', $holdId)
                        ->lockForUpdate()
                        ->firstOrFail();

                    // Validate hold
                    if (!$hold->isActive()) {
                        throw new \Exception('Hold is not active or has expired');
                    }

                    // Check if hold already used
                    if ($hold->order()->exists()) {
                        throw new \Exception('Hold has already been used');
                    }

                    // Get product
                    $product = $hold->product;

                    // Create order
                    $order = Order::create([
                        'product_id' => $hold->product_id,
                        'hold_id' => $hold->id,
                        'quantity' => $hold->quantity,
                        'total_price' => $product->price * $hold->quantity,
                        'status' => 'pending',
                    ]);

                    // Consume the hold
                    $this->holdService->consumeHold($hold);

                    // Decrement actual stock
                    $this->stockService->decrementStock($product, $hold->quantity);

                    Log::info('Order created from hold', [
                        'order_id' => $order->id,
                        'hold_id' => $hold->id,
                        'product_id' => $product->id,
                        'quantity' => $hold->quantity
                    ]);

                    return $order;
                });

            } catch (\Illuminate\Database\QueryException $e) {
                if ($e->getCode() == 40001 || str_contains($e->getMessage(), 'Deadlock')) {
                    $attempts++;
                    Log::warning('Deadlock on order creation', ['attempt' => $attempts]);

                    if ($attempts >= self::MAX_RETRIES) {
                        throw new \Exception('Failed to create order after retries');
                    }

                    usleep(rand(10000, 50000));
                    continue;
                }
                throw $e;
            }
        }

        throw new \Exception('Unexpected error creating order');
    }

    public function cancelOrder(Order $order): void
    {
        if (!$order->isPending()) {
            throw new \Exception('Only pending orders can be cancelled');
        }

        DB::transaction(function () use ($order) {
            $order->cancel();

            // Return stock
            $this->stockService->incrementStock($order->product, $order->quantity);

            Log::info('Order cancelled', [
                'order_id' => $order->id,
                'product_id' => $order->product_id,
                'quantity' => $order->quantity
            ]);
        });
    }
}

