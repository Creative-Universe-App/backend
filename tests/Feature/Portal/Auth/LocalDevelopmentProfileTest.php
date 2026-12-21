<?php

namespace Tests\Feature\Portal\Auth;

use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class LocalDevelopmentProfileTest extends TestCase
{
    public function test_staging_gateway_can_apply_pending_migrations(): void
    {
        $this->app->instance('env', 'staging');
        $token = str_repeat('a', 64);
        config(['app.staging_portal_gateway_token' => $token]);

        $url = 'https://staging.example.test/api/development-migrate.php';
        $headers = ['X-CU-Staging-Gateway' => $token];

        $this->postJson($url)->assertNotFound();
        $this->postJson($url, [], $headers)->assertNoContent();
        $this->assertTrue(DB::getSchemaBuilder()->hasColumn('notification_recipients', 'dismissed_at'));

        $this->app->instance('env', 'production');
        $this->postJson($url, [], $headers)->assertNotFound();
    }

    public function test_staging_account_provisioning_requires_the_gateway_token_and_is_repeatable(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $this->app->instance('env', 'staging');
        $token = str_repeat('a', 64);
        config([
            'app.staging_portal_gateway_token' => $token,
        ]);

        $url = 'https://staging.example.test/api/development-seed.php';
        $headers = ['X-CU-Staging-Gateway' => $token];
        $payload = ['password' => 'temporary-test-passphrase'];
        $identities = DB::table('auth_identities')->where('provider', 'local');

        $this->postJson($url, $payload, ['X-CU-Staging-Gateway' => str_repeat('b', 64)])->assertNotFound();
        $this->postJson($url, [], $headers)->assertStatus(422);
        $this->assertSame(0, $identities->count());
        $this->postJson($url, $payload, $headers)->assertNoContent();
        $this->postJson($url, $payload, $headers)->assertNoContent();
        $this->assertSame(5, $identities->count());
        $this->postJson($url, ['password' => 'admin', 'reset_password' => true], $headers)->assertNoContent();
        $this->assertSame(5, $identities->count());
        foreach ($identities->pluck('password_hash') as $hash) {
            $this->assertTrue(Hash::check('admin', $hash));
        }


        $this->app->instance('env', 'production');
        $this->postJson($url, $payload, $headers)->assertNotFound();
    }

    public function test_staging_database_status_requires_gateway_and_reports_migrations(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $this->app->instance('env', 'staging');
        $token = str_repeat('a', 64);
        config(['app.staging_portal_gateway_token' => $token]);

        $url = 'https://staging.example.test/api/development-status.php';
        $headers = ['X-CU-Staging-Gateway' => $token];

        $this->getJson($url)->assertNotFound();
        $this->getJson($url, $headers)->assertOk()->assertExactJson([
            'migration_status' => 'up_to_date',
            'local_account_count' => 0,
        ]);

        $this->app->instance('env', 'production');
        $this->getJson($url, $headers)->assertNotFound();
    }

    public function test_staging_gateway_only_allows_selected_portal_routes_over_https(): void
    {
        $this->app->instance('env', 'staging');
        $token = str_repeat('a', 64);
        config(['app.staging_portal_gateway_token' => $token]);

        $base = 'https://staging.example.test/api/portal';
        $headers = ['X-CU-Staging-Gateway' => $token];

        $this->getJson("$base/csrf")->assertNotFound();
        $this->getJson("$base/csrf", ['X-CU-Staging-Gateway' => 'incorrect'])->assertNotFound();
        $this->getJson("$base/csrf", $headers)->assertNoContent()->assertCookie('XSRF-TOKEN');
        $this->getJson("$base/session", $headers)->assertUnauthorized();
        $this->getJson("$base/notifications")->assertNotFound();
        $this->getJson("$base/notifications", $headers)->assertUnauthorized();
        $this->getJson("$base/messages/conversations")->assertNotFound();
        $this->getJson("$base/messages/conversations", $headers)->assertUnauthorized();
        $this->getJson("$base/messages/conversations/1/media", $headers)->assertNotFound();
        $this->postJson("$base/notifications/1/dismiss", [], $headers)->assertStatus(419);

        $this->getJson("$base/odcs/design/drafts")->assertNotFound();
        $this->getJson("$base/odcs/design/drafts", $headers)->assertUnauthorized();
        $this->getJson("$base/odcs/design/requests", $headers)->assertUnauthorized();
        $this->postJson("$base/odcs/design/drafts", [], $headers)->assertStatus(419);
        $this->postJson("$base/odcs/design/drafts/1/submit", [], $headers)->assertNotFound();

        $this->getJson("$base/accounts", $headers)->assertNotFound();
        $this->getJson('http://staging.example.test/api/portal/csrf', $headers)->assertNotFound();

        $this->app->instance('env', 'production');
        $this->getJson("$base/csrf", $headers)->assertNotFound();
    }

    public function test_mysql_development_profile_only_allows_opted_in_loopback_portal_routes(): void
    {
        $this->app->instance('env', 'local');
        config([
            'app.development_admin' => false,
            'app.development_portal' => true,
            'app.development_mysql_login' => true,
            'app.development_password_change' => true,
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.mysql.host' => '127.0.0.1',
            'session.driver' => 'database',
            'session.connection' => 'mysql',
        ]);

        // Use the registered routes and run the profile middleware without opening a database session.
        $runProfileMiddleware = function (string $name, string $feature, string $remoteAddress = '127.0.0.1'): Response {
            $route = $this->app['router']->getRoutes()->getByName($name);
            $this->assertContains(RequireLocalDevelopmentProfile::class.':'.$feature, $route->gatherMiddleware());
            $request = Request::create('http://localhost'.route($name, absolute: false), $route->methods()[0], server: [
                'REMOTE_ADDR' => $remoteAddress,
            ]);
            $request->setRouteResolver(fn () => $route);

            return $this->app->make(RequireLocalDevelopmentProfile::class)
                ->handle($request, fn () => response()->noContent(), $feature);
        };

        $login = fn () => $runProfileMiddleware('portal.login', 'app.development_portal');
        $response = $login();
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $this->assertSame(204, $runProfileMiddleware('portal.account.password', 'app.development_password_change')->getStatusCode());
        $this->assertThrows(fn () => $runProfileMiddleware('portal.home', 'app.development_portal'), NotFoundHttpException::class);
        $this->assertThrows(fn () => $runProfileMiddleware('portal.login', 'app.development_portal', '192.0.2.1'), NotFoundHttpException::class);

        config(['session.connection' => 'sqlite']);
        $this->assertThrows($login, NotFoundHttpException::class);

        config(['session.connection' => 'mysql', 'app.development_mysql_login' => false]);
        $this->assertThrows($login, NotFoundHttpException::class);
    }
}
