<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /**
     * Sensitive request parameters that must never be stored by Telescope.
     *
     * @var list<string>
     */
    public const HIDDEN_REQUEST_PARAMETERS = [
        '_token',
        'password',
        'password_confirmation',
        'token',
        'code',
        'recovery_code',
        'mfa_token',
        'identity_number',
        'npwp',
        'bpjs_health_number',
        'bpjs_employment_number',
    ];

    /**
     * Sensitive request headers that must never be stored by Telescope.
     *
     * @var list<string>
     */
    public const HIDDEN_REQUEST_HEADERS = [
        'authorization',
        'cookie',
        'x-csrf-token',
        'x-xsrf-token',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->hideSensitiveRequestDetails();

        $isLocal = $this->app->environment('local');

        Telescope::filter(function (IncomingEntry $entry) use ($isLocal) {
            return $isLocal;
        });
    }

    /**
     * Prevent sensitive request details from being logged by Telescope.
     */
    protected function hideSensitiveRequestDetails(): void
    {
        Telescope::hideRequestParameters(self::HIDDEN_REQUEST_PARAMETERS);
        Telescope::hideRequestHeaders(self::HIDDEN_REQUEST_HEADERS);
    }

    /**
     * Configure Telescope authorization so only super-admin in local environment can access it.
     */
    protected function authorization(): void
    {
        $this->gate();

        Telescope::auth(function ($request) {
            if (! $this->app->environment('local')) {
                abort(404);
            }

            return Gate::check('viewTelescope', [$request->user()]);
        });
    }

    /**
     * Register the Telescope gate.
     */
    protected function gate(): void
    {
        Gate::define('viewTelescope', function ($user = null) {
            if (! $this->app->environment('local')) {
                return false;
            }

            return $user !== null
                && method_exists($user, 'hasRole')
                && $user->hasRole('super-admin');
        });
    }
}
