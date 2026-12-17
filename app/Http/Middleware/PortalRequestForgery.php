<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;

final class PortalRequestForgery extends PreventRequestForgery
{
    protected function tokensMatch($request)
    {
        $matches = parent::tokensMatch($request);

        if (! $matches && str_starts_with($request->path(), 'livewire-')) {
            $sessionToken = $request->session()->token();
            $requestToken = $this->getTokenFromRequest($request);

            Log::warning('livewire.csrf_token_mismatch', [
                'route' => $request->route()?->getName(),
                'authenticated' => $request->user() !== null,
                'session_name' => $request->session()->getName(),
                'session_cookie_present' => $request->cookies->has($request->session()->getName()),
                'xsrf_cookie_present' => $request->cookies->has('XSRF-TOKEN'),
                'session_has_token' => $request->session()->has('_token'),
                'session_token_length' => is_string($sessionToken) ? strlen($sessionToken) : 0,
                'request_token_length' => is_string($requestToken) ? strlen($requestToken) : 0,
                'sec_fetch_site' => $request->header('Sec-Fetch-Site'),
            ]);
        }

        return $matches;
    }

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
