<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DevelopmentPortalLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_unified_login_prefers_local_identity_even_when_doran_credentials_would_match(): void
    {
        $this->enablePortal();
        config(['app.development_doran_accounts' => [
            'sample-admin' => ['subject' => 'employee-001', 'password_hash' => Hash::make('doran-synthetic-password')],
        ]]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', 'local-synthetic-password')->assertSuccessful();
        $this->postJson('/api/portal/login', ['username' => 'sample-admin', 'password' => 'doran-synthetic-password'])->assertUnauthorized();
        $this->assertDatabaseMissing('auth_identities', ['provider' => 'doran']);
        $this->postJson('/api/portal/login', ['username' => 'sample-admin', 'password' => 'local-synthetic-password'])
            ->assertOk()->assertJsonPath('destination', '/api/portal/home');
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
        $this->getJson('/api/portal/onboarding')->assertOk()->assertJsonPath('name', 'Employee Example');
        $this->getJson('/api/portal/home')->assertForbidden();
        $this->getJson('/api/auth/home')->assertNotFound();
        $this->postJson('/api/portal/logout')->assertNoContent();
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
