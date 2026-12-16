<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireDevelopmentAdmin
{
    public static function enabled(): bool
    {
        return app()->environment('local')
            && config('app.development_admin') === true
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.driver') === 'sqlite';
    }

    public static function mysqlPortalLoginEnabled(): bool
    {
        return app()->environment('local')
            && config('app.development_portal') === true
            && config('app.development_mysql_login') === true
            && config('database.default') === 'mysql'
            && config('database.connections.mysql.driver') === 'mysql'
            && in_array(config('database.connections.mysql.host'), ['localhost', '127.0.0.1', '::1'], true)
            && config('session.driver') === 'database'
            && in_array(config('session.connection'), [null, 'mysql'], true);
    }

    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        $mysqlPortal = self::mysqlPortalLoginEnabled() && match ($feature) {
            'app.development_portal' => $request->routeIs('portal.csrf', 'portal.login', 'portal.logout', 'portal.session',
                'portal.onboarding', 'portal.onboarding.submit', 'portal.creative-approvals', 'portal.creative-approvals.*', 'portal.account.*'),
            'app.development_password_change' => $request->routeIs('portal.account.password'),
            default => false,
        };

        // Require a direct loopback connection, not an address claimed by a proxy.
        abort_unless((self::enabled() || $mysqlPortal)
            && ($feature === null || config($feature) === true)
            && config('session.driver') === 'database'
            && in_array(config('session.connection'), [null, $mysqlPortal ? 'mysql' : 'sqlite'], true)
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true), 404);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
