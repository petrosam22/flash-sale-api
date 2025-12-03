# Flash-Sale Checkout API

A high-concurrency flash-sale system built with Laravel that prevents overselling, handles temporary reservations, and processes idempotent payment webhooks.

## Architecture Overview

### Core Invariants Enforced

1. **No Overselling**: Total (active holds + completed orders) never exceeds product stock
2. **Hold Isolation**: Each hold reserves stock, making it unavailable to others
3. **Idempotent Webhooks**: Same webhook processed once regardless of duplicates/retries
4. **Out-of-Order Safety**: Webhooks arriving before order creation are handled correctly
5. **Atomic Operations**: All state changes use database transactions with pessimistic locking

### Concurrency Strategy

- **Pessimistic Locking**: `SELECT FOR UPDATE` on products during stock operations
- **Retry Logic**: Automatic retry with exponential backoff for deadlocks (max 3 attempts)
- **Transaction Isolation**: All critical operations wrapped in database transactions
- **Cache Invalidation**: Stock cache cleared after any inventory change
- **Idempotency Keys**: Unique constraint on webhook events table

## Setup Instructions

### Requirements
- PHP 8.2+
- MySQL 8.0+ (InnoDB)
- Composer
- Redis (optional, can use database cache)

### Installation

```bash
# Clone and install
git clone <repository-url>
cd flash-sale-api
composer install

# Configure environment
cp .env.example .env
php artisan key:generate

# Update .env with your database settings
DB_CONNECTION=mysql
DB_DATABASE=flash_sale
DB_USERNAME=root
DB_PASSWORD=

# Choose cache driver (redis, database, file)
CACHE_DRIVER=redis
QUEUE_CONNECTION=database

# Run migrations and seed
php artisan migrate
php artisan db:seed

# Setup queue tables (if using database queue)
php artisan queue:table
php artisan migrate
```

### Running the Application

```bash
# Start the development server
php artisan serve

# In separate terminals:

# Run queue worker (processes background jobs)
php artisan queue:work

# Run scheduler (releases expired holds every minute)
php artisan schedule:work
```

## API Endpoints

### 1. Get Product
```bash
GET /api/products/{id}

Response:
{
  "id": 1,
  "name": "Limited Edition Item",
  "price": "99.99",
  "stock": 100,
  "available_stock": 85  # After accounting for active holds
}
```

### 2. Create Hold
```bash
POST /api/holds
Content-Type: application/json

{
  "product_id": 1,
  "qty": 5
}

Success Response (201):
{
  "hold_id": 123,
  "product_id": 1,
  "quantity": 5,
  "expires_at": "2024-01-15T10:32:00Z",
  "status": "active"
}

Error Response (400):
{
  "error": "Failed to create hold",
  "message": "Insufficient stock. Available: 3, Requested: 5"
}
```

### 3. Create Order
```bash
POST /api/orders
Content-Type: application/json

{
  "hold_id": 123
}

Success Response (201):
{
  "order_id": 456,
  "product_id": 1,
  "quantity": 5,
  "total_price": "499.95",
  "status": "pending"
}

Error Response (400):
{
  "error": "Failed to create order",
  "message": "Hold is not active or has expired"
}
```

### 4. Payment Webhook
```bash
POST /api/payments/webhook
Content-Type: application/json

{
  "idempotency_key": "webhook-abc123",
  "order_id": 456,
  "payment_status": "success"  # or "failure"
}

Response (200):
{
  "webhook_event_id": 789,
  "processing_status": "completed",
  "payment_status": "success"
}
```

## Testing

### Run All Tests
```bash
php artisan test
```

### Run Specific Test Suites
```bash
# Test concurrency and race conditions
php artisan test --filter HoldConcurrencyTest

# Test hold expiry
php artisan test --filter HoldExpiryTest

# Test webhook idempotency
php artisan test --filter WebhookIdempotencyTest

# Test basic product functionality
php artisan test --filter ProductTest
```

### Key Test Scenarios Covered

1. **Parallel Hold Attempts**: 20 concurrent requests for 10 items - only 10 succeed
2. **Race Condition at Boundary**: Two requests for 3 items when 5 available - one fails
3. **Hold Expiry**: Expired holds automatically release availability
4. **Webhook Idempotency**: Same key sent 3 times processes once
5. **Out-of-Order Webhook**: Webhook arrives before order creation
6. **Failed Payment**: Order cancelled and stock returned

## Monitoring & Logs

### Structured Logging

All critical operations are logged with context:

```bash
# View logs
tail -f storage/logs/laravel.log
```

### Key Metrics Logged

- Hold creation/release with product_id, quantity, timestamps
- Stock changes with before/after values
- Deadlock retries with attempt counts
- Webhook processing with idempotency keys
- Cache invalidation events

### Sample Log Entries

```
[2024-01-15 10:30:00] local.INFO: Hold created {"hold_id":123,"product_id":1,"quantity":5}
[2024-01-15 10:30:15] local.WARNING: Deadlock detected, retrying {"attempt":1,"product_id":1}
[2024-01-15 10:31:00] local.INFO: Webhook already processed (idempotent) {"idempotency_key":"abc123"}
[2024-01-15 10:32:05] local.INFO: Stock cache invalidated {"product_id":1}
```

## Performance Optimizations

### Caching Strategy
- Product available stock cached for 5 minutes
- Invalidated on any hold/order/cancellation
- Supports Redis, Memcached, database, or file cache

### Database Indexes
- `products.stock` - Fast stock lookups
- `holds.status, expires_at` - Efficient expiry queries
- `webhook_events.idempotency_key` - Unique constraint for deduplication
- `orders.hold_id` - Unique constraint prevents duplicate usage

### Background Processing
- Hold expiry runs every minute via Laravel Scheduler
- Queue workers handle webhook processing
- Prevents blocking user requests

## Troubleshooting

### Deadlocks
- Automatic retry with exponential backoff
- Check logs for `Deadlock detected` warnings
- Consider increasing `innodb_lock_wait_timeout`

### Stock Inconsistencies
- Run `php artisan cache:clear` to invalidate stale cache
- Verify no manual database changes bypassed the service layer

### Webhook Processing Issues
- Check `webhook_events` table for `failed` status
- Review logs for error traces
- Webhooks are retried automatically by the queue worker

## Design Decisions

### Why Pessimistic Locking?
Optimistic locking (version numbers) requires retry logic in the application. For flash sales with high contention, pessimistic locking (`SELECT FOR UPDATE`) provides better consistency with built-in database-level conflict resolution.

### Why 2-Minute Holds?
Balances user experience (enough time to complete checkout) with inventory availability (doesn't lock stock indefinitely).

### Why Database Queue?
Simplifies deployment without additional infrastructure. For production, use Redis queue for better performance.

### Why Separate WebhookEvent Table?
Enforces idempotency at the database level with unique constraints. Allows tracking webhook history and debugging out-of-order deliveries.

## Production Considerations

1. **Use Redis for cache and queue** - Better performance than database
2. **Enable query logging** - Monitor slow queries and optimize indexes
3. **Set up horizontal scaling** - Multiple queue workers for webhook processing
4. **Implement rate limiting** - Protect against DDoS during flash sales
5. **Add monitoring** - Track hold expiry job execution, deadlock rates, webhook latency
6. **Database connection pooling** - Use persistent connections for high concurrency

---

**Built with Laravel 12 | Tested for High Concurrency | Production-Ready**
