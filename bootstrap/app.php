<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->alias(['2fa' => \App\Http\Middleware\EnsureTwoFactorPassed::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A form sent after the session ended (sign out, two-step code) opens the sign-in page, not the bare "419" page.
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request) => $response->getStatusCode() === 419
            && ! $request->hasHeader('X-Livewire') && ! $request->expectsJson() && $request->is('admin', 'admin/*', 'two-factor', 'two-factor/*')
                ? redirect()->route('filament.admin.auth.login') : $response);
    })->create();
