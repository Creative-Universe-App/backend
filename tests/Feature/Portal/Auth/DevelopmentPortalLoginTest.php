<?php

namespace Tests\Feature\Portal\Auth;

use App\Services\Development\DevelopmentProfile;
use App\Services\Development\StagingDatabaseSession;
use App\Services\Portal\DeviceSessionRegistry;
use Database\Seeders\DevAccountSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DevelopmentPortalLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_mariadb_portal_profile_requires_loopback_and_matching_session_connection(): void
    {
        $this->enablePortal();
        $originalConnection = config('database.default');
        config([
            'app.development_mysql_login' => true,
            'database.default' => 'mariadb',
            'database.connections.mariadb.host' => '127.0.0.1',
            'session.connection' => 'mariadb',
        ]);

        try {
            $this->assertTrue(DevelopmentProfile::mysqlPortalLoginEnabled());

            config(['session.connection' => 'mysql']);
            $this->assertFalse(DevelopmentProfile::mysqlPortalLoginEnabled());

            config(['session.connection' => null, 'database.connections.mariadb.host' => 'db.example.test']);
            $this->assertFalse(DevelopmentProfile::mysqlPortalLoginEnabled());
        } finally {
            config(['database.default' => $originalConnection]);
        }
    }

    public function test_local_portal_fixtures_sign_in_with_their_own_role(): void
    {
        $this->enablePortal();
        $this->seed(DevAccountSeeder::class);
        $this->seed(DevAccountSeeder::class);
        $this->assertDatabaseCount('auth_identities', 5);

        foreach (['root' => 'admin', 'user' => 'member', 'creative' => 'creative_designer', 'manager' => 'manager', 'spv' => 'spv'] as $username => $role) {
            $this->postJson('/api/portal/login', ['username' => $username, 'password' => 'admin'])->assertOk();
            $this->getJson('/api/portal/session')->assertOk()->assertExactJson(['state' => 'completed', 'role' => $role]);
            $this->postJson('/api/portal/logout')->assertNoContent();
        }
    }

    public function test_successful_portal_auth_responses_report_laravel_timing(): void
    {
        $this->enablePortal();
        $this->seed(DevAccountSeeder::class);

        $this->getJson('/api/portal/session')->assertUnauthorized()->assertHeaderMissing('Server-Timing');
        $csrf = $this->getJson('/api/portal/csrf')->assertNoContent();
        $login = $this->postJson('/api/portal/login', ['username' => 'root', 'password' => 'admin'])->assertOk();
        $session = $this->getJson('/api/portal/session')->assertOk();

        foreach ([$csrf, $login, $session] as $response) {
            $this->assertMatchesRegularExpression('/^laravel;dur=\d+\.\d, portal_db;dur=\d+\.\d$/', $response->headers->get('Server-Timing', ''));
        }
        $timings = implode(', ', $login->headers->all('Server-Timing'));
        $this->assertMatchesRegularExpression('/portal_lookup_db;dur=\d+\.\d/', $timings);
        $this->assertMatchesRegularExpression('/portal_reservation_db;dur=\d+\.\d/', $timings);
        $this->assertMatchesRegularExpression('/portal_open_db;dur=\d+\.\d/', $timings);
    }

    public function test_staging_session_writes_skip_the_duplicate_read_and_do_not_restore_deleted_sessions(): void
    {
        $connection = DB::connection();
        $session = new StagingDatabaseSession($connection, 'sessions', 120);
        $sessionId = 'new-session-fixture';
        $this->assertSame('', $session->read($sessionId));

        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $this->assertTrue($session->write($sessionId, 'new-value'));
            $this->assertCount(1, $connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $concurrent = new StagingDatabaseSession($connection, 'sessions', 120);
        $this->assertSame('new-value', $concurrent->read($sessionId));
        $concurrent->destroy($sessionId);
        $this->assertTrue($session->write($sessionId, 'late-value'));
        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
    }

    public function test_fixture_cannot_reserve_a_device_with_a_stale_credential(): void
    {
        $this->enablePortal();
        $this->seed(DevAccountSeeder::class);
        $identity = DB::table('auth_identities')->where('username', 'root')->first();
        DB::table('auth_identities')->where('id', $identity->id)->update(['password_hash' => Hash::make('fixture-rotated')]);

        try {
            app(DeviceSessionRegistry::class)->reserve(
                $identity->user_id, 'stale-fixture-token', 'Fixture', null,
                [$identity->id, $identity->password_hash], portalFixture: true,
            );
            $this->fail('Stale fixture credentials reserved a device.');
        } catch (HttpException $error) {
            $this->assertSame(401, $error->getStatusCode());
        }

        $this->assertDatabaseCount('account_device_sessions', 0);
        $this->postJson('/api/portal/login', ['username' => 'root', 'password' => 'fixture-rotated'])->assertOk();
    }

    public function test_development_account_seeder_rejects_production(): void
    {
        $this->enablePortal();
        $this->app->instance('env', 'production');

        $this->expectExceptionMessage('Local Portal provisioning is disabled.');
        $this->artisan('db:seed', ['--class' => DevAccountSeeder::class, '--force' => true])->run();
    }

    public function test_unified_login_prefers_local_identity_even_when_doran_credentials_would_match(): void
    {
        $this->enablePortal();
        $this->getJson('/api/portal/session')->assertUnauthorized();
        config(['app.development_doran_accounts' => [
            'sample-admin' => ['subject' => 'employee-001', 'password_hash' => Hash::make('doran-synthetic-password')],
        ]]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', 'local-synthetic-password')->assertSuccessful();
        $this->postJson('/api/portal/login', ['username' => 'sample-admin', 'password' => 'doran-synthetic-password'])->assertUnauthorized();
        $this->assertDatabaseMissing('auth_identities', ['provider' => 'doran']);
        $this->postJson('/api/portal/login', ['username' => 'sample-admin', 'password' => 'local-synthetic-password'])
            ->assertOk()->assertJsonPath('destination', '/api/portal/home');
        $this->getJson('/api/portal/session')->assertOk()->assertExactJson(['state' => 'completed', 'role' => 'admin']);
        $this->getJson('/api/portal/home')->assertOk()->assertJsonPath('role', 'admin');
        $this->getJson('/api/dev/admin/home')->assertUnauthorized();
        DB::table('user_roles')->update(['access_enabled' => false]);
        $this->getJson('/api/portal/home')->assertForbidden();
        $this->getJson('/api/portal/home')->assertUnauthorized();
        $this->postJson('/api/portal/login', ['username' => 'sample-admin', 'password' => 'doran-synthetic-password'])->assertUnauthorized();
        $this->assertDatabaseCount('auth_identities', 1);
    }

    public function test_doran_sandbox_accounts_are_stable_and_start_with_a_limited_session(): void
    {
        $this->enablePortal();
        $hash = Hash::make('doran-synthetic-password');
        config(['app.development_doran_accounts' => [
            'employee' => ['subject' => 'employee-001', 'password_hash' => $hash, 'name' => 'Employee Example'],
            'renamed' => ['subject' => 'employee-001', 'password_hash' => $hash, 'name' => 'Changed Source Name'],
        ]]);
        $this->postJson('/api/portal/login', ['username' => 'employee', 'password' => 'doran-synthetic-password'])
            ->assertOk()->assertJsonPath('state', 'onboarding_required')->assertJsonPath('destination', '/api/portal/onboarding');
        $this->getJson('/api/portal/session')->assertOk()->assertExactJson(['state' => 'onboarding_required', 'role' => null]);
        $this->getJson('/api/portal/onboarding')->assertOk()->assertJsonPath('name', 'Employee Example');
        $this->getJson('/api/portal/home')->assertForbidden();
        $this->getJson('/api/auth/home')->assertNotFound();
        $this->postJson('/api/portal/logout')->assertNoContent();
        $this->getJson('/api/portal/session')->assertUnauthorized();
        $this->getJson('/api/portal/onboarding')->assertUnauthorized();
        $this->postJson('/api/portal/login', ['username' => 'renamed', 'password' => 'doran-synthetic-password'])->assertOk();
        $this->getJson('/api/portal/onboarding')->assertOk()->assertJsonPath('name', 'Employee Example');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('auth_identities', [
            'provider' => 'doran', 'provider_subject' => 'sandbox:employee-001', 'username' => 'renamed', 'password_hash' => null,
        ]);
        $this->assertDatabaseHas('account_device_sessions', ['provider' => 'doran', 'slot' => 1, 'revoked_at' => null]);
    }

    public function test_portal_and_adapter_fail_closed_in_their_default_configuration(): void
    {
        $this->enablePortal();
        config(['app.development_portal' => false]);
        $this->postJson('/api/portal/login', ['username' => 'employee', 'password' => 'doran-synthetic-password'])->assertNotFound();
        $this->assertDatabaseCount('sessions', 0);
        config(['app.development_portal' => true]);
        $this->postJson('/api/portal/login', ['username' => 'employee', 'password' => 'doran-synthetic-password'])
            ->assertServiceUnavailable()->assertJsonPath('code', 'doran_unavailable');
        config(['app.development_doran_accounts' => ['employee' => ['password_hash' => Hash::make('doran-synthetic-password')]]]);
        $this->postJson('/api/portal/login', ['username' => 'employee', 'password' => 'doran-synthetic-password'])
            ->assertStatus(502)->assertJsonPath('code', 'doran_invalid_identity');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('account_device_sessions', 0);
        $this->app->instance('env', 'production');
        $this->getJson('/api/portal/csrf')->assertNotFound();
    }

    public function test_doran_http_login_requires_a_stable_subject_before_creating_a_user(): void
    {
        $this->enablePortal();
        $url = 'https://api.doran.id/api/dorangroup/login';
        config([
            'app.doran_api_url' => $url,
            'app.doran_api_key' => 'synthetic-key',
            'app.doran_api_subject_field' => 'id',
            'app.doran_api_name_field' => 'profile.full_name',
        ]);

        Http::preventStrayRequests();
        Http::fakeSequence($url.'*')
            ->push(['status' => false])
            ->push(['status' => true])
            ->push(['status' => true, 'id' => 123, 'profile' => ['full_name' => ' Synthetic Employee ']]);

        $credentials = ['username' => 'employee', 'password' => 'synthetic-password'];
        $this->postJson('/api/portal/login', $credentials)
            ->assertUnauthorized()->assertJsonPath('code', 'doran_rejected');
        $this->postJson('/api/portal/login', $credentials)
            ->assertStatus(502)->assertJsonPath('code', 'doran_invalid_identity');
        $this->assertDatabaseCount('users', 0);
        $this->postJson('/api/portal/login', $credentials)
            ->assertOk()->assertJsonPath('state', 'onboarding_required');
        $this->assertDatabaseHas('users', ['name' => 'Synthetic Employee']);
        $this->assertDatabaseHas('auth_identities', [
            'provider' => 'doran',
            'provider_subject' => '123',
            'username' => 'employee',
            'password_hash' => null,
        ]);
        Http::assertSent(fn ($request) => $request->url() === $url.'?X-API-KEY=synthetic-key'
            && $request->method() === 'POST'
            && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
            && $request->data() === $credentials + ['X-API-KEY' => 'synthetic-key', 'from' => 'creative']);
    }

    private function enablePortal(): void
    {
        $this->app->instance('env', 'local');
        config([
            'app.development_admin' => true,
            'app.development_portal' => true,
            'app.development_doran_accounts' => [],
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'session.driver' => 'database',
        ]);
        $this->withoutMiddleware(PreventRequestForgery::class);
    }
}
