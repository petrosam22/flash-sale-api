<?php
// app/Jobs/ReleaseExpiredHolds.php
namespace App\Jobs;

use App\Services\HoldService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ReleaseExpiredHolds implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    public function __construct()
    {
        //
    }

    public function handle(HoldService $holdService): void
    {
        Log::info('Starting expired holds release job');

        try {
            $releasedCount = $holdService->releaseExpiredHolds();

            Log::info('Expired holds release job completed', [
                'released_count' => $releasedCount
            ]);
        } catch (\Exception $e) {
            Log::error('Expired holds release job failed', [
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('ReleaseExpiredHolds job failed permanently', [
            'error' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString()
        ]);
    }
}
