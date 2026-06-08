<?php

namespace App\Providers;

use App\Services\Payments\ApprovingPaymentGateway;
use App\Services\Payments\PaymentGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Swap this binding in tests to simulate flaky external processing for the auto-retry path.
        $this->app->bind(PaymentGateway::class, ApprovingPaymentGateway::class);
    }

    public function boot(): void
    {
        // Per-user money limiter: protects deposit/withdraw/transfer.
        RateLimiter::for('money', function (Request $request) {
            $key = $request->user()?->id ?: $request->ip();

            return Limit::perMinute(20)->by($key)->response(
                fn (Request $r, array $headers) => response()->json(
                    ['error' => ['code' => 'RATE_LIMITED', 'message' => 'Too many requests. Please slow down.']],
                    429,
                    $headers,
                )
            );
        });

        // Auth limiter keyed by IP+email so one NAT cannot lock out everyone.
        RateLimiter::for('auth', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip().'|'.(string) $request->input('email'))->response(
                fn (Request $r, array $headers) => response()->json(
                    ['error' => ['code' => 'RATE_LIMITED', 'message' => 'Too many attempts. Please slow down.']],
                    429,
                    $headers,
                )
            );
        });
    }
}
