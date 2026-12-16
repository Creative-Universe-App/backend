<?php

namespace Tests\Feature\Fixtures\Auth;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LocalPortalSessionTest extends TestCase
{
    use RefreshDatabase;

    private array $jars = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'app.local_portal_fixture' => true,
            'session.driver' => 'database',
            'session.lifetime' => 30,
        ]);
        $this->app->bind(PreventRequestForgery::class, FixtureRequestForgery::class);
    }

    public function test_four_devices_stay_active_until_the_owner_selects_one_for_replacement(): void
    {
        $this->send('fifth', 'GET', '/api/auth/me')->assertUnauthorized();
        $this->fixture('admin-one');
        $this->fixture('admin-two');

        $other = $this->login('other', 'admin-two')->assertOk()->json('device_id');
        $devices = [];
        foreach (range(1, 4) as $browser) {
            $devices[] = $this->login((string) $browser, 'admin-one')->assertOk()->json('device_id');
        }

        $this->login('fifth', 'admin-one')->assertConflict()->assertJsonCount(4, 'devices')
            ->assertJsonPath('devices.0.id', $devices[0])->assertJsonMissing(['id' => $other]);
        $this->send('fifth', 'GET', '/api/auth/me')->assertUnauthorized();
        $this->login('fifth', 'admin-one', ['replace_device_id' => $other])->assertNotFound();
        $this->send('1', 'GET', '/api/auth/me')->assertOk();
        $this->login('fifth', 'admin-one', ['replace_device_id' => $devices[0]])->assertOk();
        $this->send('1', 'GET', '/api/auth/me')->assertUnauthorized();
        $this->send('2', 'GET', '/api/auth/me')->assertOk();
        $this->send('other', 'GET', '/api/auth/me')->assertOk();
        $this->send('fifth', 'GET', '/api/auth/devices')->assertOk()->assertJsonCount(4, 'devices');
    }

    public function test_session_rotation_and_csrf(): void
    {
        $this->fixture('admin-one');
        $this->send('browser', 'GET', '/sanctum/csrf-cookie')->assertNoContent();
        $anonymous = DB::table('sessions')->value('id');
        $this->send('browser', 'POST', '/api/auth/login', ['username' => 'admin-one', 'password' => 'fixture-password'], false)->assertStatus(419);
        $this->login('browser', 'admin-one')->assertOk();
        $this->assertDatabaseMissing('sessions', ['id' => $anonymous]);
        $this->assertDatabaseCount('sessions', 1);
        $this->send('browser', 'POST', '/api/auth/logout', [], false)->assertStatus(419);
        $this->send('browser', 'GET', '/api/auth/me')->assertOk();
    }

    public function test_existing_session_uses_current_role_and_disabled_accounts_are_revoked(): void
    {
        $user = $this->fixture('admin-one');
        $this->login('browser', 'admin-one')->assertOk();
        $this->send('browser', 'GET', '/api/auth/admin')->assertOk();
        DB::table('user_roles')->where('user_id', $user)->update(['role' => 'member']);
        $this->send('browser', 'GET', '/api/auth/admin')->assertForbidden();
        $this->send('browser', 'GET', '/api/auth/me')->assertOk()->assertJsonPath('role', 'member');
        $this->login('another', 'admin-one')->assertUnauthorized();
        DB::table('user_roles')->where('user_id', $user)->update(['access_enabled' => false]);
        $this->send('browser', 'GET', '/api/auth/me')->assertForbidden();
        DB::table('user_roles')->where('user_id', $user)->update(['role' => 'admin', 'access_enabled' => true]);
        $this->send('browser', 'GET', '/api/auth/me')->assertUnauthorized();
    }

    public function test_device_revoke_and_logout_remain_scoped_to_the_owner(): void
    {
        $this->fixture('admin-one');
        $this->fixture('admin-two');
        $current = $this->login('current', 'admin-one')->assertOk()->json('device_id');
        $target = $this->login('target', 'admin-one')->assertOk()->json('device_id');
        $other = $this->login('other', 'admin-two')->assertOk()->json('device_id');
        $this->send('current', 'DELETE', "/api/auth/devices/$other")->assertNotFound();
        $this->send('current', 'DELETE', "/api/auth/devices/$current")->assertConflict();
        $this->send('current', 'DELETE', "/api/auth/devices/$target")->assertNoContent();
        $this->send('target', 'GET', '/api/auth/me')->assertUnauthorized();
        $this->login('target', 'admin-one')->assertOk();
        $this->send('target', 'POST', '/api/auth/logout')->assertNoContent();
        $this->send('target', 'GET', '/api/auth/me')->assertUnauthorized();
        $this->login('target', 'admin-one')->assertOk();
        $this->send('current', 'POST', '/api/auth/logout-all')->assertUnprocessable();
        $this->send('current', 'POST', '/api/auth/logout-all', ['confirm' => true])->assertNoContent();
        $this->send('target', 'GET', '/api/auth/me')->assertUnauthorized();
        $this->send('current', 'GET', '/api/auth/me')->assertUnauthorized();
        $this->send('other', 'GET', '/api/auth/me')->assertOk();
    }

    public function test_bad_credentials_are_audited_and_repeated_attempts_throttled(): void
    {
        $this->freezeTime();
        $this->fixture('admin-one');
        $this->fixture('company', 'doran');
        $this->login('browser', 'company')->assertUnauthorized();
        foreach (range(1, 19) as $attempt) {
            $this->login('browser', 'admin-one', ['password' => 'wrong'])->assertUnauthorized();
        }
        $this->login('browser', 'admin-one')->assertTooManyRequests();
        $this->assertDatabaseCount('account_device_sessions', 0);
        $this->assertDatabaseCount('auth_audit_events', 20);
        $this->assertSame(['invalid_credentials'], DB::table('auth_audit_events')->distinct()->pluck('reason_code')->all());
    }

    public function test_fixture_routes_are_fail_closed_without_test_opt_in(): void
    {
        config(['app.local_portal_fixture' => false]);
        $this->login('browser', 'admin-one')->assertNotFound();
        $this->send('browser', 'GET', '/api/auth/me')->assertNotFound();
        $this->assertDatabaseCount('account_device_sessions', 0);
    }

    public function test_registry_cannot_allocate_a_fractional_slot(): void
    {
        $user = $this->fixture('admin-one');
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('CHECK constraint failed');
        DB::table('account_device_sessions')->insert([
            'user_id' => $user, 'slot' => 1.5, 'token_hash' => hash('sha256', 'fixture'),
            'provider' => 'local', 'device_label' => 'fixture',
            'created_at' => now(), 'last_activity_at' => now(),
        ]);
    }

    private function fixture(string $username, string $provider = 'local', string $role = 'admin'): int
    {
        $user = DB::table('users')->insertGetId(['name' => $username]);
        DB::table('auth_identities')->insert([
            'user_id' => $user, 'provider' => $provider, 'provider_subject' => $username,
            'username' => $username, 'password_hash' => $provider === 'local' ? Hash::make('fixture-password') : null,
        ]);
        DB::table('user_roles')->insert(['user_id' => $user, 'role' => $role, 'access_enabled' => true]);

        return $user;
    }

    private function login(string $browser, string $username, array $extra = []): TestResponse
    {
        if (! isset($this->jars[$browser]['XSRF-TOKEN'])) {
            $this->send($browser, 'GET', '/sanctum/csrf-cookie')->assertNoContent();
        }

        return $this->send($browser, 'POST', '/api/auth/login', $extra + [
            'username' => $username, 'password' => 'fixture-password', 'device_label' => $browser,
        ]);
    }

    private function send(string $browser, string $method, string $uri, array $data = [], bool $csrf = true): TestResponse
    {
        Auth::forgetGuards();
        $manager = $this->app['session'];
        $manager->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $cookies = $this->jars[$browser] ?? [];
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($csrf && isset($cookies['XSRF-TOKEN'])) {
            $server['HTTP_X_XSRF_TOKEN'] = $cookies['XSRF-TOKEN'];
        }
        $response = $this->call($method, $uri, $data, $cookies, [], $server);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->jars[$browser][$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    }
}

class FixtureRequestForgery extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
