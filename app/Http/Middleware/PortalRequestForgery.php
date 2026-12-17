<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Symfony\Component\HttpFoundation\Cookie;

final class PortalRequestForgery extends PreventRequestForgery
{
    protected function newCookie($request, $config)
    {
        $cookieName = $request->hasSession()
            && $request->session()->getName() === ConfigureTelegramMiniAppSession::miniAppSessionCookie()
            ? ConfigureTelegramMiniAppSession::MINI_APP_XSRF_COOKIE
            : 'XSRF-TOKEN';

        return new Cookie(
            $cookieName,
            $request->session()->token(),
            $this->availableAt(60 * $config['lifetime']),
            $config['path'],
            $config['domain'],
            $config['secure'],
            false,
            false,
            $config['same_site'] ?? null,
            $config['partitioned'] ?? false
        );
    }
}
