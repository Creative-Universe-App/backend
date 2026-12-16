<?php

namespace Tests\Feature\Development\Admin;

use App\Models\User;
use App\Services\Portal\DeviceSessionRegistry;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DevelopmentAdminTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'synthetic-test-password';

    public function test_password_change_rolls_back_credentials_and_device_revocation_when_audit_fails(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'app.development_password_change' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->artisan('dev:provision-admin second-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $ids = DB::table('users')->orderBy('id')->pluck('id');
        $devices = app(DeviceSessionRegistry::class);
        $devices->reserve($ids[0], 'synthetic-own-rollback', 'Other browser', null);
        $devices->reserve($ids[1], 'synthetic-foreign-rollback', 'Foreign browser', null);
        DB::unprepared("CREATE TRIGGER reject_dev_password_audit BEFORE INSERT ON auth_audit_events WHEN NEW.reason_code = 'dev_password_changed' BEGIN SELECT RAISE(ABORT, 'synthetic password audit failure'); END");

        $this->postJson('/api/dev/admin/password', ['current_password' => self::PASSWORD, 'new_password' => 'synthetic-new-password'])->assertInternalServerError();
        $this->assertTrue(Hash::check(self::PASSWORD, DB::table('auth_identities')->where('user_id', $ids[0])->value('password_hash')));
        $this->assertNotNull($devices->touch($ids[0], 'synthetic-own-rollback'));
        $this->assertNotNull($devices->touch($ids[1], 'synthetic-foreign-rollback'));
        $this->assertDatabaseMissing('auth_audit_events', ['user_id' => $ids[0], 'reason_code' => 'dev_password_changed']);
        $this->getJson('/api/dev/admin/home')->assertOk();
    }

    public function test_admin_can_change_own_password_only_after_verifying_current_password(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'app.development_password_change' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $payload = ['current_password' => 'incorrect-password', 'new_password' => ' synthetic-new-password '];
        config(['app.development_password_change' => false]);
        $this->postJson('/api/dev/admin/password', $payload)->assertNotFound();
        config(['app.development_password_change' => true]);
        $this->postJson('/api/dev/admin/password', $payload)->assertUnprocessable();
        $this->assertTrue(Hash::check(self::PASSWORD, DB::table('auth_identities')->value('password_hash')));
        $payload['current_password'] = self::PASSWORD;
        $this->postJson('/api/dev/admin/password', $payload)->assertNoContent();
        $this->assertTrue(Hash::check(' synthetic-new-password ', DB::table('auth_identities')->value('password_hash')));
        $this->assertDatabaseHas('auth_audit_events', ['reason_code' => 'dev_password_changed']);
        $this->getJson('/api/dev/admin/home')->assertUnauthorized();
    }

    public function test_password_change_rejects_a_development_account_linked_to_doran(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'app.development_password_change' => true, 'session.driver' => 'database']);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        DB::table('auth_identities')->insert([
            'user_id' => DB::table('users')->value('id'), 'provider' => 'doran',
            'provider_subject' => 'synthetic-doran', 'username' => 'sample-admin',
        ]);

        $this->postJson('/api/dev/admin/password', ['current_password' => self::PASSWORD, 'new_password' => 'synthetic-new-password'])
            ->assertForbidden();
        $this->assertTrue(Hash::check(self::PASSWORD, DB::table('auth_identities')->where('provider', 'local')->value('password_hash')));
        $this->assertDatabaseMissing('auth_audit_events', ['reason_code' => 'dev_password_changed']);
        $this->getJson('/api/dev/admin/home')->assertOk();
    }

    public function test_development_admin_can_replace_one_device_and_confirm_logout_all(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->artisan('dev:provision-admin other-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $account = DB::table('auth_identities')->where('username', 'sample-admin')->value('user_id');
        $other = DB::table('auth_identities')->where('username', 'other-admin')->value('user_id');
        $devices = app(DeviceSessionRegistry::class);
        $keep = $devices->reserve($account, 'keep', 'Keep browser', null);
        $replace = $devices->reserve($account, 'replace', 'Replace browser', null);
        $devices->reserve($account, 'third', 'Third browser', null);
        $devices->reserve($account, 'fourth', 'Fourth browser', null);
        $foreign = $devices->reserve($other, 'foreign', 'Foreign browser', null);
        $login = ['username' => 'sample-admin', 'password' => self::PASSWORD, 'device_label' => 'Fifth browser'];

        $this->postJson('/api/dev/admin/login', $login + ['replace_device_id' => $foreign])->assertNotFound();
        $this->postJson('/api/dev/admin/login', $login)->assertConflict()
            ->assertJsonPath('code', 'device_limit')->assertJsonCount(4, 'devices')
            ->assertJsonPath('devices.1.device_label', 'Replace browser')->assertJsonStructure(['devices' => [['last_activity_at']]]);
        $this->getJson('/api/dev/admin/home')->assertUnauthorized();
        $this->assertSame($replace, $devices->touch($account, 'replace'));
        $current = $this->postJson('/api/dev/admin/login', $login + ['replace_device_id' => $replace])->assertOk()->json('device_id');
        $this->assertNull($devices->touch($account, 'replace'));
        $this->assertSame($keep, $devices->touch($account, 'keep'));
        $this->getJson('/api/dev/admin/devices')->assertOk()->assertJsonPath('current_device_id', $current)
            ->assertJsonCount(4, 'devices')->assertJsonPath('devices.3.device_label', 'Fifth browser');

        $this->postJson('/api/dev/admin/logout-all', ['confirm' => false])->assertUnprocessable();
        $this->getJson('/api/dev/admin/home')->assertOk();
        $this->postJson('/api/dev/admin/logout-all', ['confirm' => true])->assertNoContent();
        $this->getJson('/api/dev/admin/home')->assertUnauthorized();
        $this->assertCount(0, $devices->devices($account));
        $this->assertSame($foreign, $devices->touch($other, 'foreign'));
        $this->assertDatabaseHas('auth_audit_events', ['reason_code' => 'dev_logout_all', 'user_id' => $account]);
    }

    public function test_cli_recovery_requires_opt_in_and_the_sole_active_development_admin(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->artisan('dev:provision-admin other-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $account = DB::table('auth_identities')->where('username', 'sample-admin')->value('user_id');
        $other = DB::table('auth_identities')->where('username', 'other-admin')->value('user_id');
        $password = 'synthetic-recovery-password';

        $this->artisan("dev:recover-last-admin $account")->assertFailed();
        config(['app.development_password_change' => true]);
        $this->artisan("dev:recover-last-admin $account")
            ->expectsConfirmation("Recover development Admin account $account?", 'no')->assertFailed();
        $this->artisan("dev:recover-last-admin $account")
            ->expectsConfirmation("Recover development Admin account $account?", 'yes')
            ->expectsQuestion('New password', $password)->expectsQuestion('Confirm new password', 'mismatch')->assertFailed();
        $this->artisan("dev:recover-last-admin $account")
            ->expectsConfirmation("Recover development Admin account $account?", 'yes')
            ->expectsQuestion('New password', $password)->expectsQuestion('Confirm new password', $password)->assertFailed();
        $this->assertTrue(Hash::check(self::PASSWORD, DB::table('auth_identities')->where('user_id', $account)->value('password_hash')));

        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        DB::table('user_roles')->where('user_id', $other)->update(['access_enabled' => false]);
        foreach ([$account, $other] as $user) {
            DB::table('personal_access_tokens')->insert([
                'tokenable_type' => User::class, 'tokenable_id' => $user, 'name' => 'Synthetic token',
                'token' => hash('sha256', "synthetic-$user"),
            ]);
        }
        $this->artisan("dev:recover-last-admin $other")
            ->expectsConfirmation("Recover development Admin account $other?", 'yes')
            ->expectsQuestion('New password', $password)->expectsQuestion('Confirm new password', $password)->assertFailed();
        $this->artisan("dev:recover-last-admin $account")
            ->expectsConfirmation("Recover development Admin account $account?", 'yes')
            ->expectsQuestion('New password', $password)->expectsQuestion('Confirm new password', $password)->assertSuccessful();

        $this->assertSame(0, DB::table('account_device_sessions')->where('user_id', $account)->whereNotNull('slot')->count());
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $account, 'tokenable_type' => User::class]);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $other, 'tokenable_type' => User::class]);
        $this->assertDatabaseHas('auth_audit_events', ['reason_code' => 'dev_password_recovered', 'user_id' => $account]);
        $this->getJson('/api/dev/admin/home')->assertUnauthorized();
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertUnauthorized();
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => $password])->assertOk();
    }

    public function test_access_history_returns_only_the_latest_100_own_events_in_insertion_order(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->artisan('dev:provision-admin second-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $ids = DB::table('users')->orderBy('id')->pluck('id');
        $devices = app(DeviceSessionRegistry::class);
        for ($i = 0; $i < 105; $i++) {
            $devices->audit('event_'.$i, $ids[0]);
            $devices->audit('foreign_'.$i, $ids[1]);
        }

        $events = $this->getJson('/api/dev/admin/history')->assertOk()->assertJsonCount(100, 'events')->json('events');
        $this->assertSame(array_map(fn ($i) => 'event_'.$i, range(104, 5)), array_column($events, 'reason_code'));
    }

    public function test_admin_access_history_contains_only_own_events_and_requires_current_access(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->artisan('dev:provision-admin second-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->getJson('/api/dev/admin/history')->assertUnauthorized();
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $ids = DB::table('users')->orderBy('id')->pluck('id');
        app(DeviceSessionRegistry::class)->audit('foreign_event', $ids[1]);
        $response = $this->getJson('/api/dev/admin/history')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.reason_code', 'signed_in');
        $response->assertJsonMissing(['reason_code' => 'foreign_event'])->assertJsonMissingPath('events.0.user_id');
        DB::table('user_roles')->where('user_id', $ids[0])->update(['access_enabled' => false]);
        $this->getJson('/api/dev/admin/history')->assertForbidden();
        $this->getJson('/api/dev/admin/history')->assertUnauthorized();
    }

    public function test_profile_name_change_writes_audit_atomically(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $user = DB::table('users')->value('id');

        $this->patchJson('/api/dev/admin/profile', ['name' => 'Updated'])->assertOk();
        $this->assertDatabaseHas('auth_audit_events', ['user_id' => $user, 'reason_code' => 'dev_profile_updated']);

        DB::unprepared("CREATE TRIGGER reject_dev_profile_audit BEFORE INSERT ON auth_audit_events WHEN NEW.reason_code = 'dev_profile_updated' BEGIN SELECT RAISE(ABORT, 'synthetic profile audit failure'); END");
        $this->patchJson('/api/dev/admin/profile', ['name' => 'Rolled back'])->assertInternalServerError();
        $this->assertDatabaseHas('users', ['id' => $user, 'name' => 'Updated']);
    }

    public function test_admin_can_update_only_own_name_with_strict_validation(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->artisan('dev:provision-admin second-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->patchJson('/api/dev/admin/profile', ['name' => 'Changed'])->assertUnauthorized();
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $ids = DB::table('users')->orderBy('id')->pluck('id');
        $this->patchJson('/api/dev/admin/profile', ['name' => 'Changed', 'id' => $ids[1]])->assertUnprocessable();
        $this->patchJson('/api/dev/admin/profile', ['name' => ''])->assertUnprocessable();
        $this->patchJson('/api/dev/admin/profile', ['name' => 'Changed'])->assertOk()->assertJsonPath('name', 'Changed')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseHas('users', ['id' => $ids[0], 'name' => 'Changed']);
        $this->assertDatabaseMissing('users', ['id' => $ids[1], 'name' => 'Changed']);
        DB::table('user_roles')->where('user_id', $ids[0])->update(['access_enabled' => false]);
        $this->patchJson('/api/dev/admin/profile', ['name' => 'Denied'])->assertForbidden();
        $this->assertDatabaseMissing('users', ['id' => $ids[0], 'name' => 'Denied']);
    }

    public function test_admin_can_read_only_own_profile_with_no_store(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->getJson('/api/dev/admin/profile')->assertUnauthorized();
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $id = DB::table('users')->value('id');
        $this->getJson('/api/dev/admin/profile')->assertOk()->assertJsonPath('id', $id)
            ->assertJsonPath('role', 'admin')->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonMissingPath('password_hash');
        DB::table('user_roles')->where('user_id', $id)->update(['access_enabled' => false]);
        $this->getJson('/api/dev/admin/profile')->assertForbidden();
        $this->getJson('/api/dev/admin/profile')->assertUnauthorized();
    }

    public function test_admin_can_list_and_revoke_only_own_other_devices(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->artisan('dev:provision-admin second-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $users = DB::table('users')->orderBy('id')->pluck('id');
        $devices = app(DeviceSessionRegistry::class);
        $own = $devices->reserve($users[0], 'synthetic-own-device', 'Other browser', null);
        $foreign = $devices->reserve($users[1], 'synthetic-foreign-device', 'Foreign browser', null);
        $response = $this->getJson('/api/dev/admin/devices')->assertOk()->assertJsonCount(2, 'devices')
            ->assertHeader('Cache-Control', 'no-store, private');
        $current = $response->json('current_device_id');
        $this->deleteJson('/api/dev/admin/devices/'.$foreign)->assertNotFound();
        $this->deleteJson('/api/dev/admin/devices/'.$current)->assertStatus(409);
        $this->deleteJson('/api/dev/admin/devices/'.$own)->assertNoContent();
        $this->assertDatabaseHas('auth_audit_events', ['user_id' => $users[0], 'reason_code' => 'dev_device_revoked']);
        $this->deleteJson('/api/dev/admin/devices/'.$own)->assertNotFound();
        $this->assertNotNull($devices->touch($users[1], 'synthetic-foreign-device'));
        $this->assertNull($devices->touch($users[0], 'synthetic-own-device'));
        DB::table('user_roles')->where('user_id', $users[0])->update(['access_enabled' => false]);
        $this->getJson('/api/dev/admin/devices')->assertForbidden();
        $this->getJson('/api/dev/admin/devices')->assertUnauthorized();
    }

    public function test_device_revoke_rolls_back_if_audit_write_fails(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $user = DB::table('users')->value('id');
        $devices = app(DeviceSessionRegistry::class);
        $device = $devices->reserve($user, 'synthetic-rollback-device', 'Other browser', null);
        DB::unprepared("CREATE TRIGGER reject_dev_revoke_audit BEFORE INSERT ON auth_audit_events WHEN NEW.reason_code = 'dev_device_revoked' BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");

        $this->deleteJson('/api/dev/admin/devices/'.$device)->assertInternalServerError();
        $this->assertNotNull($devices->touch($user, 'synthetic-rollback-device'));
        $this->assertDatabaseMissing('auth_audit_events', ['user_id' => $user, 'reason_code' => 'dev_device_revoked']);
    }

    public function test_only_opted_in_loopback_development_exposes_the_admin_portal(): void
    {
        config(['session.driver' => 'database']);
        $this->app->instance('env', 'local');
        $this->getJson('/api/dev/admin/home')->assertNotFound();
        config(['app.development_admin' => true]);
        $this->getJson('/api/dev/admin/home')->assertUnauthorized();
        $this->getJson('http://external.invalid/api/dev/admin/home')->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.7'])->getJson('/api/dev/admin/home')->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->getJson('/api/auth/home')->assertNotFound();
        $this->app->instance('env', 'production');
        $this->getJson('/api/dev/admin/home')->assertNotFound();
        $this->artisan('dev:provision-admin sample-admin')->assertFailed();
    }

    public function test_provisioned_admin_can_log_in_but_current_role_and_enabled_status_control_home(): void
    {
        $this->app->instance('env', 'local');
        config(['app.development_admin' => true, 'session.driver' => 'database', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->artisan('dev:provision-admin sample-admin')->assertFailed();
        $this->assertTrue(Hash::check(self::PASSWORD, DB::table('auth_identities')->value('password_hash')));
        $this->assertDatabaseCount('users', 1);

        // Laravel's feature client does not supply browser origin metadata. The socket smoke tests CSRF separately.
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => 'wrong'])->assertUnauthorized();
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $this->getJson('/api/dev/admin/home')->assertOk()->assertJsonPath('role', 'admin');
        DB::table('user_roles')->update(['role' => 'member']);
        $this->getJson('/api/dev/admin/home')->assertForbidden();
        DB::table('user_roles')->update(['role' => 'admin']);
        $this->getJson('/api/dev/admin/home')->assertUnauthorized();
        Auth::forgetGuards();
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        DB::table('user_roles')->update(['role' => 'admin', 'access_enabled' => false]);
        $this->getJson('/api/dev/admin/home')->assertForbidden();
        DB::table('user_roles')->update(['access_enabled' => true]);
        Auth::forgetGuards();
        $this->postJson('/api/dev/admin/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertOk();
        $this->postJson('/api/dev/admin/logout')->assertNoContent();
        Auth::forgetGuards();
        $this->getJson('/api/dev/admin/home')->assertUnauthorized();
    }
}
