<?php

namespace App\Models;

use App\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookEvent extends Model
{
        protected $fillable = [
        'idempotency_key',
        'order_id',
        'payment_status',
        'processing_status',
        'payload',
        'processed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'processed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isProcessed(): bool
    {
        return $this->processing_status === 'completed';
    }

    public function markAsProcessing(): void
    {
        $this->update(['processing_status' => 'processing']);
    }

    public function markAsCompleted(): void
    {
        $this->update([
            'processing_status' => 'completed',
            'processed_at' => now(),
        ]);
    }

}
