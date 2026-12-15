<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class ConfigureTelegramMiniAppSession
{
    public const MINI_APP_CONTEXT_COOKIE = 'chuklov-mini-app-context';

    public const MINI_APP_CONTEXT_HEADER = 'X-Client-Context';

    public const MINI_APP_CONTEXT_VALUE = 'telegram-mini-app';

    public const MINI_APP_XSRF_COOKIE = 'XSRF-TOKEN-MINI-APP';

    public static function miniAppSessionCookie(): string
    {
        $cookie = (string) config('session.cookie');

        return str_ends_with($cookie, '-mini-app') ? $cookie : $cookie.'-mini-app';
    }

    public function handle(Request $request, Closure $next): Response
    {
        $regularSessionCookie = (string) config('session.cookie');
        $sessionCookie = self::miniAppSessionCookie();
        $session = app('session')->driver();
        $originalSessionName = $session->getName();
        $originalSessionConfig = [
            'session.cookie' => config('session.cookie'),
            'session.secure' => config('session.secure'),
            'session.same_site' => config('session.same_site'),
            'session.partitioned' => config('session.partitioned'),
        ];
        $isMiniApp = $this->isMiniAppRequest($request);

        $session->setName($isMiniApp ? $sessionCookie : $regularSessionCookie);

        if ($isMiniApp) {
            config([
                'session.cookie' => $sessionCookie,
                'session.secure' => true,
                'session.same_site' => 'none',
                'session.partitioned' => true,
            ]);
        }

        try {
            $response = $next($request);

            if ($this->establishesMiniAppContext($request)) {
                $response->headers->setCookie($this->miniAppContextCookie());
            }

            return $response;
        } finally {
            $session->setName($originalSessionName);
            config($originalSessionConfig);
        }
    }

    private function isMiniAppRequest(Request $request): bool
    {
        if (! $this->isClientPortalRequest($request)) {
            return false;
        }

        if ($this->isMiniAppEntry($request) || $this->hasMiniAppContextHeader($request)) {
            return true;
        }

        return $request->cookies->has(self::MINI_APP_CONTEXT_COOKIE);
    }

    private function establishesMiniAppContext(Request $request): bool
    {
        return $this->isClientPortalRequest($request)
            && ($this->isMiniAppEntry($request) || $this->hasMiniAppContextHeader($request));
    }

    private function isClientPortalRequest(Request $request): bool
    {
        if ($request->is('admin', 'admin/*', 'livewire', 'livewire/*')) {
            return false;
        }

        return $request->path() === '/'
            || $request->is('portal', 'portal/*', 'r/*', 'gift-certificates', 'gift-certificates/*');
    }

    private function hasMiniAppContextHeader(Request $request): bool
    {
        return $request->headers->get(self::MINI_APP_CONTEXT_HEADER) === self::MINI_APP_CONTEXT_VALUE;
    }

    private function miniAppContextCookie(): Cookie
    {
        return new Cookie(
            self::MINI_APP_CONTEXT_COOKIE,
            self::MINI_APP_CONTEXT_VALUE,
            0,
            (string) config('session.path'),
            config('session.domain'),
            true,
            true,
            false,
            'none',
            true,
        );
    }

    private function isMiniAppEntry(Request $request): bool
    {
        if ($request->is('portal/telegram/launch/*')) {
            return true;
        }

        return $request->isMethod('GET')
            && $request->path() === '/'
            && is_string($request->query('telegram_entry'))
            && trim($request->query('telegram_entry')) !== '';
    }
}
