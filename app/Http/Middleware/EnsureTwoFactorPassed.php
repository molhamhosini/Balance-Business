<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A signed-in user with two-step verification on must enter their code before anything else opens. */
class EnsureTwoFactorPassed
{
    public const SESSION_KEY = 'two_factor_passed';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && method_exists($user, 'hasTwoFactor') && $user->hasTwoFactor()
            && $request->session()->get(self::SESSION_KEY) !== $user->getKey()) {
            if ($request->isMethod('GET') && ! $request->expectsJson()) {
                $request->session()->put('url.intended', $request->fullUrl());
            }
            if ($request->hasHeader('X-Livewire')) {
                return response()->json(['message' => 'Two-step verification required.'], 403);
            }

            return redirect()->route('two-factor.challenge');
        }

        return $next($request);
    }
}
