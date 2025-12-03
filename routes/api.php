<?php
// routes/api.php

 use App\Http\Controllers\Api\HoldController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\ProductController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;





/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Flash Sale API Routes

// Product endpoint - Get product details with available stock
Route::get('/products/{id}', [ProductController::class, 'show'])
    ->name('products.show');

// Hold endpoint - Create temporary stock reservation
Route::post('/holds', [HoldController::class, 'store'])
    ->name('holds.store');

// Order endpoint - Convert hold to order
Route::post('/orders', [OrderController::class, 'store'])
    ->name('orders.store');

// Payment webhook - Handle payment provider callbacks (idempotent)
Route::post('/payments/webhook', [PaymentWebhookController::class, 'handle'])
    ->name('payments.webhook');

// Optional: Add these if you need additional endpoints for testing/debugging

// Get all products (useful for testing)
Route::get('/products', function () {
    return response()->json(\App\Models\Product::all());
})->name('products.index');

// Get specific order (useful for checking status)
Route::get('/orders/{id}', function ($id) {
    $order = \App\Models\Order::with(['product', 'hold'])->findOrFail($id);
    return response()->json([
        'id' => $order->id,
        'product_id' => $order->product_id,
        'product_name' => $order->product->name,
        'quantity' => $order->quantity,
        'total_price' => $order->total_price,
        'status' => $order->status,
        'created_at' => $order->created_at,
        'updated_at' => $order->updated_at,
    ]);
})->name('orders.show');

// Get specific hold (useful for checking status)
Route::get('/holds/{id}', function ($id) {
    $hold = \App\Models\Hold::with('product')->findOrFail($id);
    return response()->json([
        'id' => $hold->id,
        'product_id' => $hold->product_id,
        'product_name' => $hold->product->name,
        'quantity' => $hold->quantity,
        'status' => $hold->status,
        'expires_at' => $hold->expires_at,
        'is_active' => $hold->isActive(),
        'created_at' => $hold->created_at,
    ]);
})->name('holds.show');

// Health check endpoint
Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'timestamp' => now()->toIso8601String(),
        'database' => DB::connection()->getPdo() ? 'connected' : 'disconnected',
        'cache' => Cache::getStore() instanceof \Illuminate\Cache\Repository ? 'active' : 'inactive',
    ]);
})->name('health');

// Debug endpoint - Get system stats (disable in production!)
Route::get('/debug/stats', function () {
    if (app()->environment('production')) {
        abort(404);
    }

    return response()->json([
        'products' => \App\Models\Product::count(),
        'active_holds' => \App\Models\Hold::where('status', 'active')
            ->where('expires_at', '>', now())
            ->count(),
        'total_holds' => \App\Models\Hold::count(),
        'pending_orders' => \App\Models\Order::where('status', 'pending')->count(),
        'paid_orders' => \App\Models\Order::where('status', 'paid')->count(),
        'cancelled_orders' => \App\Models\Order::where('status', 'cancelled')->count(),
        'webhook_events' => \App\Models\WebhookEvent::count(),
        'cache_driver' => config('cache.default'),
        'queue_driver' => config('queue.default'),
    ]);
})->name('debug.stats');
    