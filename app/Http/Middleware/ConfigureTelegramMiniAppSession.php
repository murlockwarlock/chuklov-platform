<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ConfigureTelegramMiniAppSession
{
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
        $isMiniApp = $request->cookies->has($sessionCookie) || $this->isMiniAppEntry($request);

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
            return $next($request);
        } finally {
            $session->setName($originalSessionName);
            config($originalSessionConfig);
        }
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
