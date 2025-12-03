<?php

namespace App\Services;

use App\Models\Order;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentService
{
    private const MAX_RETRIES = 5;

    public function __construct(
        private OrderService $orderService
    ) {}

    public function processWebhook(
        string $idempotencyKey,
        ?int $orderId,
        string $paymentStatus,
        array $payload
    ): WebhookEvent {
        // First, upsert the webhook event for idempotency
        $webhookEvent = $this->upsertWebhookEvent(
            $idempotencyKey,
            $orderId,
            $paymentStatus,
            $payload
        );

        // If already processed, return immediately
        if ($webhookEvent->isProcessed()) {
            Log::info('Webhook already processed (idempotent)', [
                'idempotency_key' => $idempotencyKey
            ]);
            return $webhookEvent;
        }

        // Try to acquire processing lock
        if (!$this->acquireProcessingLock($webhookEvent)) {
            Log::info('Webhook already being processed', [
                'idempotency_key' => $idempotencyKey
            ]);
            // Wait and return the event
            sleep(1);
            return $webhookEvent->fresh();
        }

        try {
            $this->processWebhookEvent($webhookEvent);
        } catch (\Exception $e) {
            $webhookEvent->update(['processing_status' => 'failed']);
            Log::error('Webhook processing failed', [
                'idempotency_key' => $idempotencyKey,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }

        return $webhookEvent->fresh();
    }

    private function upsertWebhookEvent(
        string $idempotencyKey,
        ?int $orderId,
        string $paymentStatus,
        array $payload
    ): WebhookEvent {
        return DB::transaction(function () use ($idempotencyKey, $orderId, $paymentStatus, $payload) {
            // Try to find existing event
            $existing = WebhookEvent::where('idempotency_key', $idempotencyKey)->first();

            if ($existing) {
                // Update order_id if it was null (out-of-order webhook)
                if ($existing->order_id === null && $orderId !== null) {
                    $existing->update(['order_id' => $orderId]);
                }
                return $existing;
            }

            // Create new event
            return WebhookEvent::create([
                'idempotency_key' => $idempotencyKey,
                'order_id' => $orderId,
                'payment_status' => $paymentStatus,
                'processing_status' => 'pending',
                'payload' => $payload,
            ]);
        });
    }

    private function acquireProcessingLock(WebhookEvent $webhookEvent): bool
    {
        // Atomic update to mark as processing
        $updated = DB::table('webhook_events')
            ->where('id', $webhookEvent->id)
            ->where('processing_status', 'pending')
            ->update(['processing_status' => 'processing']);

        return $updated > 0;
    }

    private function processWebhookEvent(WebhookEvent $webhookEvent): void
    {
        $attempts = 0;

        while ($attempts < self::MAX_RETRIES) {
            try {
                DB::transaction(function () use ($webhookEvent) {
                    // Handle case where webhook arrives before order creation
                    if ($webhookEvent->order_id === null) {
                        Log::warning('Webhook received before order creation', [
                            'idempotency_key' => $webhookEvent->idempotency_key
                        ]);

                        // Mark as completed, will be handled when order is created
                        $webhookEvent->markAsCompleted();
                        return;
                    }

                    // Get order with lock
                    $order = Order::where('id', $webhookEvent->order_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    // Process based on payment status
                    if ($webhookEvent->payment_status === 'success') {
                        if ($order->isPending()) {
                            $order->markAsPaid();
                            Log::info('Order marked as paid', ['order_id' => $order->id]);
                        }
                    } else {
                        // Payment failed - cancel order and return stock
                        if ($order->isPending()) {
                            $this->orderService->cancelOrder($order);
                            Log::info('Order cancelled due to payment failure', [
                                'order_id' => $order->id
                            ]);
                        }
                    }

                    $webhookEvent->markAsCompleted();
                });

                return;

            } catch (\Illuminate\Database\QueryException $e) {
                if ($e->getCode() == 40001 || str_contains($e->getMessage(), 'Deadlock')) {
                    $attempts++;
                    Log::warning('Deadlock processing webhook', ['attempt' => $attempts]);

                    if ($attempts >= self::MAX_RETRIES) {
                        throw new \Exception('Failed to process webhook after retries');
                    }

                    usleep(rand(10000, 50000));
                    continue;
                }
                throw $e;
            }
        }
    }

    public function handleOutOfOrderWebhook(int $orderId): void
    {
        // Check if there's a webhook for this order that arrived early
        $webhookEvent = WebhookEvent::where('order_id', $orderId)
            ->where('processing_status', 'completed')
            ->first();

        if ($webhookEvent) {
            Log::info('Processing out-of-order webhook for new order', [
                'order_id' => $orderId,
                'webhook_id' => $webhookEvent->id
            ]);

            // Re-process the webhook now that the order exists
            $this->processWebhookEvent($webhookEvent);
        }
    }
}
