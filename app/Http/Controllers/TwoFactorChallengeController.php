<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\LoginLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/** Second step of signing in: the 6-digit code from the authenticator app, or a one-time recovery code. */
class TwoFactorChallengeController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        if (! $user->hasTwoFactor() || $request->session()->get(EnsureTwoFactorPassed::SESSION_KEY) === $user->getKey()) {
            return redirect()->intended(filament()->getUrl());
        }

        return view('auth.two-factor-challenge');
    }

    public function verify(Request $request)
    {
        $request->validate(['code' => 'required|string|max:32']);
        $user = $request->user();
        $key = '2fa:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['code' => __('Too many attempts. Try again in :n seconds.', ['n' => RateLimiter::availableIn($key)])]);
        }

        $ok = $user->verifyTwoFactor((string) $request->input('code'));
        if (! $ok) {
            RateLimiter::hit($key, 300);
            LoginLog::record('2fa_failed', $user);
            if (RateLimiter::attempts($key) >= 5) {
                // Too many wrong codes: end the session so the password has to be entered again.
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect(filament()->getLoginUrl());
            }

            return back()->withErrors(['code' => __('The code is not correct.')]);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put(EnsureTwoFactorPassed::SESSION_KEY, $user->getKey());
        LoginLog::record($ok === 'recovery' ? 'recovery_used' : '2fa_passed', $user);

        return redirect()->intended(filament()->getUrl());
    }

    public function cancel(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect(filament()->getLoginUrl());
    }
}
