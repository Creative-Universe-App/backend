<?php

namespace App\Services\Development;

final class DevelopmentProfile
{
    public static function sqliteAdminEnabled(): bool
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
}
