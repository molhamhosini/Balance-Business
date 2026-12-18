<?php

namespace App\Providers;

use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One per request, so a page can read why "post now" left a voucher as a draft.
        $this->app->scoped(\App\Services\Pro\ProService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Passwords: at least 10 characters with letters and numbers (used by every password field).
        Password::defaults(fn () => Password::min(10)->letters()->numbers());

        if ($this->app->isProduction()) {
            // Error pages on the live site never show code, settings or database details, even if .env says otherwise.
            config(['app.debug' => false]);
            if (str_starts_with((string) config('app.url'), 'https://')) {
                URL::forceScheme('https');
            }
        }

        // Sign-in history (who, when, from which IP and browser).
        Event::listen(Login::class, function (Login $e) {
            if ($e->user instanceof User && $e->user->is_active) {
                LoginLog::record('login', $e->user);
            }
        });
        Event::listen(Failed::class, function (Failed $e) {
            LoginLog::record('failed', $e->user instanceof User ? $e->user : null, (string) ($e->credentials['email'] ?? ''));
        });
        Event::listen(Logout::class, function (Logout $e) {
            if ($e->user instanceof User) {
                LoginLog::record('logout', $e->user);
            }
        });
        User::updated(function (User $u) {
            if ($u->wasChanged('password')) {
                LoginLog::record('password_changed', $u);
            }
        });
    }
}
