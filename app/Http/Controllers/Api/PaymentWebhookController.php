<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class PaymentWebhookController extends Controller
{
    public function __construct(
        private PaymentService $paymentService
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'idempotency_key' => 'required|string|max:255',
            'order_id' => 'nullable|integer|exists:orders,id',
            'payment_status' => 'required|in:success,failure',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            $webhookEvent = $this->paymentService->processWebhook(
                idempotencyKey: $request->input('idempotency_key'),
                orderId: $request->input('order_id'),
                paymentStatus: $request->input('payment_status'),
                payload: $request->all()
            );

            Log::info('Webhook processed', [
                'idempotency_key' => $request->input('idempotency_key'),
                'webhook_event_id' => $webhookEvent->id,
                'status' => $webhookEvent->processing_status
            ]);

            return response()->json([
                'webhook_event_id' => $webhookEvent->id,
                'processing_status' => $webhookEvent->processing_status,
                'payment_status' => $webhookEvent->payment_status,
            ], 200);

        } catch (\Exception $e) {
            Log::error('Webhook handling error', [
                'idempotency_key' => $request->input('idempotency_key'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'error' => 'Failed to process webhook',
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
