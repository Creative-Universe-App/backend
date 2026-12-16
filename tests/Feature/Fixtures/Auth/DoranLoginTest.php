<?php

namespace Tests\Feature\Fixtures\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DoranLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_stable_subject_resolves_the_same_account_after_a_username_change(): void
    {
        config(['app.local_portal_fixture' => true]);

        $id = $this->attempt('fixture-original')->assertOk()
            ->assertJsonPath('state', 'onboarding_required')->json('id');

        $this->attempt('fixture-renamed')->assertOk()->assertJsonPath('id', $id)
            ->assertSessionHas('doran_fixture_candidate_id', $id);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('auth_identities', 1);
        $this->assertDatabaseHas('auth_identities', [
            'user_id' => $id, 'provider' => 'doran', 'provider_subject' => 'fixture-001',
            'username' => 'fixture-renamed', 'password_hash' => null,
        ]);
        $this->assertGuest('web');
        $this->getJson('/api/auth/admin')->assertUnauthorized();
        $this->assertDatabaseCount('account_device_sessions', 0);
    }

    public function test_missing_subject_does_not_provision_an_account(): void
    {
        config(['app.local_portal_fixture' => true]);

        $this->attempt('fixture-incomplete')->assertStatus(502)->assertJsonPath('code', 'doran_invalid_identity');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('auth_identities', 0);
        $this->assertGuest('web');
    }

    public function test_matching_contact_and_username_do_not_link_or_overwrite_accounts(): void
    {
        config(['app.local_portal_fixture' => true]);
        $local = $this->localIdentity('fixture-original');

        $doran = $this->attempt('fixture-original')->assertOk()->json('id');

        $this->assertNotSame($local, $doran);
        $this->assertDatabaseHas('users', ['id' => $local, 'email' => 'shared@example.invalid']);
        $this->assertDatabaseHas('users', ['id' => $doran, 'email' => null]);
        $this->assertDatabaseHas('auth_identities', ['provider' => 'local', 'provider_subject' => 'fixture-001', 'user_id' => $local]);
        $this->assertDatabaseHas('auth_identities', ['provider' => 'doran', 'provider_subject' => 'fixture-001', 'user_id' => $doran]);
    }

    public function test_provider_failure_never_falls_back_to_valid_local_credentials(): void
    {
        config(['app.local_portal_fixture' => true]);
        $this->localIdentity('fixture-unavailable');
        $this->localIdentity('fixture-rejected');

        $this->attempt('fixture-unavailable')->assertStatus(503)->assertJsonPath('code', 'doran_unavailable');
        $this->attempt('fixture-rejected')->assertUnauthorized()->assertJsonPath('code', 'doran_rejected');
        $this->assertGuest('web');
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('auth_identities', 2);
        $this->assertDatabaseCount('account_device_sessions', 0);
        $this->assertDatabaseHas('auth_audit_events', [
            'provider' => 'doran', 'reason_code' => 'doran_unavailable', 'user_id' => null,
        ]);
    }

    public function test_fixture_is_disabled_by_default(): void
    {
        $this->attempt('fixture-original')->assertNotFound();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_overlapping_first_logins_cannot_create_an_orphan_or_duplicate_account(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $scratch = sys_get_temp_dir();
        $file = tempnam($scratch, 'cu-be05-');
        $this->assertIsString($file);
        $this->assertSame(realpath($scratch), realpath(dirname($file)));

        try {
            $config = array_replace(config('database.connections.sqlite'), [
                'url' => null, 'database' => $file, 'busy_timeout' => 1, 'foreign_key_constraints' => true,
            ]);
            config([
                'database.connections.doran_a' => $config,
                'database.connections.doran_b' => $config,
                'app.local_portal_fixture' => true,
            ]);
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'doran_a']));
            $a = DB::connection('doran_a');
            $b = DB::connection('doran_b');
            $this->assertNotSame($a->getPdo(), $b->getPdo());
            $this->assertSame($a->selectOne('PRAGMA database_list')->file, $b->selectOne('PRAGMA database_list')->file);
            $this->assertSame(1, (int) $b->selectOne('PRAGMA foreign_keys')->foreign_keys);

            DB::setDefaultConnection('doran_a');
            $a->beginTransaction();
            $id = $this->attempt('fixture-original')->assertOk()->json('id');
            DB::setDefaultConnection('doran_b');
            $this->attempt('fixture-original')->assertStatus(503)->assertJsonPath('code', 'doran_identity_busy');
            $this->assertSame(0, $b->table('users')->count());

            $a->commit();
            $this->attempt('fixture-original')->assertOk()->assertJsonPath('id', $id);
            $this->assertSame(1, $b->table('users')->count());
            $this->assertSame(1, $b->table('auth_identities')->count());
        } finally {
            DB::setDefaultConnection('sqlite');
            DB::purge('doran_a');
            DB::purge('doran_b');
            unlink($file);
        }
    }

    private function attempt(string $username): TestResponse
    {
        return $this->postJson('/api/auth/doran/login', ['username' => $username, 'password' => 'fixture-only']);
    }

    private function localIdentity(string $username): int
    {
        $id = DB::table('users')->insertGetId(['email' => $username === 'fixture-original' ? 'shared@example.invalid' : null]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => 'admin', 'access_enabled' => true]);
        DB::table('auth_identities')->insert([
            'user_id' => $id, 'provider' => 'local', 'provider_subject' => $username === 'fixture-original' ? 'fixture-001' : $username,
            'username' => $username, 'password_hash' => Hash::make('fixture-only'),
        ]);

        return $id;
    }
}
