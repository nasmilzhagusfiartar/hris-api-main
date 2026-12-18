<?php

namespace App\Providers;

use App\Helpers\ResponseHelper;
use App\Interfaces\OptionRepositoryInterface;
use App\Interfaces\StoreRepositoryInterface;
use App\Repositories\OptionRepository;
use App\Repositories\StoreRepository;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Register repository bindings
        $this->app->bind(OptionRepositoryInterface::class, OptionRepository::class);
        $this->app->bind(StoreRepositoryInterface::class, StoreRepository::class);

        if ($this->app->environment('local') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {

            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);

            $this->app->register(TelescopeServiceProvider::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Implicitly grant "super-admin" role all permissions via Laravel Gate (also honored by Spatie Permission middleware)
        Gate::before(function ($user, string $ability) {
            if ($ability === 'viewTelescope') {
                return null;
            }

            return method_exists($user, 'hasRole') && $user->hasRole('super-admin') ? true : null;
        });

        RateLimiter::for('login', function (Request $request) {
            $email = Str::lower(trim((string) $request->input('email', '')));
            $ip = (string) $request->ip();

            $tooManyResponse = function (Request $req, array $headers) {
                $retryAfter = max(1, (int) ($headers['Retry-After'] ?? 60));
                $remainingMinutes = max(1, (int) ceil($retryAfter / 60));

                return ResponseHelper::jsonResponse(
                    false,
                    "Too many failed login attempts. Please try again in {$remainingMinutes} minutes.",
                    [
                        'locked' => true,
                        'lockout_minutes' => $remainingMinutes,
                        'retry_after' => $retryAfter,
                    ],
                    429
                )->withHeaders($headers);
            };

            return [
                // Per-account + IP limit (looser than 5-attempt/15m custom lockout so custom lockout takes precedence)
                Limit::perMinute(10)->by($email.'|'.$ip)->response($tooManyResponse),
                // High per-IP ceiling to mitigate mass credential-stuffing across many accounts
                Limit::perMinute(60)->by('login-ip|'.$ip)->response($tooManyResponse),
            ];
        });
    }
}
