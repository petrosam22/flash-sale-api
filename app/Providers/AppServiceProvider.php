<?php

namespace App\Providers;

use App\Services\HoldService;
use App\Services\OrderService;
use App\Services\StockService;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
    $this->app->singleton(PaymentService::class, function ($app) {
  return new PaymentService(
        $app->make(\App\Services\OrderService::class)
    );    });

    $this->app->singleton(HoldService::class, function ($app) {
        return new HoldService(

                    $app->make(\App\Services\StockService::class)

        );
    });
   $this->app->singleton(OrderService::class);

    $this->app->singleton(StockService::class, function ($app) {
        return new StockService();
    });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);
    }
}
