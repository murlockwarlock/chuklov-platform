<?php

use App\Http\Middleware\ConfigureTelegramMiniAppSession;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PortalRequestForgery;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: 'REMOTE_ADDR',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->web(
            prepend: [ConfigureTelegramMiniAppSession::class],
            replace: [PreventRequestForgery::class => PortalRequestForgery::class],
            append: [HandleInertiaRequests::class],
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['source_detail', 'attribution_source_detail', 'anamnesis', 'complaints', 'goals', 'chronic_conditions', 'operations', 'injuries', 'medicines', 'supplements', 'clinical_answers', 'answers', 'pain_not_measured']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || ($request->routeIs('portal.profile.cities', 'portal.family.invite') && $request->expectsJson()),
        );
        $exceptions->report(function (Throwable $exception): void {
            if (! app()->bound('request')) {
                return;
            }

            $request = request();
            if (! $request->routeIs('portal.bookings.reschedule')) {
                return;
            }

            Log::error('portal.booking.reschedule.exception', [
                'organization_id' => config('tenancy.default_organization_id'),
                'booking_id' => $request->route('bookingId'),
                'exception_class' => $exception::class,
                'exception_code' => (string) $exception->getCode(),
                'exception_file' => basename($exception->getFile()),
                'exception_line' => $exception->getLine(),
            ]);
        });
    })->create();
