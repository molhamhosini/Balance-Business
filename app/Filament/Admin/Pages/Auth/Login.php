<?php

namespace App\Filament\Admin\Pages\Auth;

use App\Models\LoginLog;
use App\Models\User;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Sign-in with a second brake: besides Filament's limit per IP (5 a minute), an account is paused
 * for 15 minutes after 10 wrong passwords from anywhere, so a password cannot be guessed slowly from many IPs.
 */
class Login extends \Filament\Pages\Auth\Login
{
    public const MAX_PER_ACCOUNT = 10;

    public function authenticate(): ?LoginResponse
    {
        $email = mb_strtolower(trim((string) ($this->data['email'] ?? '')));
        $key = 'login-account:'.sha1($email);

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_ACCOUNT)) {
            LoginLog::record('lockout', User::where('email', $email)->first(), $email);

            throw ValidationException::withMessages([
                'data.email' => __('This account is paused after too many wrong passwords. Try again in :n minutes.', ['n' => (int) ceil(RateLimiter::availableIn($key) / 60)]),
            ]);
        }

        $user = $email !== '' ? User::where('email', $email)->first() : null;

        try {
            $response = parent::authenticate();
        } catch (ValidationException $e) {
            if ($user && ! $user->is_active && \Illuminate\Support\Facades\Hash::check((string) ($this->data['password'] ?? ''), $user->password)) {
                LoginLog::record('inactive', $user);
            } else {
                RateLimiter::hit($key, 15 * 60);
            }

            throw $e;
        }

        if ($response) {
            RateLimiter::clear($key);
        }

        return $response;
    }
}
