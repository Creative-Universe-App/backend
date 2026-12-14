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

    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        // Require a direct loopback connection, not an address claimed by a proxy.
        abort_unless(self::enabled()
            && ($feature === null || config($feature) === true)
            && config('session.driver') === 'database'
            && in_array(config('session.connection'), [null, 'sqlite'], true)
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true), 404);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
