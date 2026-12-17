<?php

namespace Tests\Feature\Portal\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\InteractsWithDevelopmentPortal;
use Tests\TestCase;

class AccountSettingsTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_admin_can_reset_another_local_admin_password(): void
    {
        $this->setUpPortal();
        config(['app.development_password_change' => true]);
        $this->artisan('dev:provision-admin second-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->login('admin', 'sample-admin');
        $this->login('second', 'second-admin');
        $id = DB::table('auth_identities')->where('username', 'second-admin')->value('user_id');
        $this->requestFrom('admin', 'GET', '/api/portal/local-admins?q=second-admin')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id)->assertJsonMissingPath('data.0.password_hash');
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/local-admins')->assertForbidden();
        $input = ['new_password' => 'replacement-synthetic-password', 'reason' => 'Synthetic recovery'];
        $this->requestFrom('second', 'POST', "/api/portal/accounts/$id/reset-admin-password", $input)->assertForbidden();
        $oldHash = DB::table('auth_identities')->where('user_id', $id)->value('password_hash');
        DB::unprepared("CREATE TRIGGER reject_admin_reset BEFORE INSERT ON account_admin_events WHEN NEW.action = 'local_password_reset' BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$id/reset-admin-password", $input)->assertInternalServerError();
        $this->assertSame($oldHash, DB::table('auth_identities')->where('user_id', $id)->value('password_hash'));
        $this->requestFrom('second', 'GET', '/api/portal/home')->assertOk();
        $this->assertDatabaseMissing('auth_audit_events', ['user_id' => $id, 'reason_code' => 'dev_password_reset']);
        DB::unprepared('DROP TRIGGER reject_admin_reset');
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$id/reset-admin-password", $input)->assertNoContent();
        $this->requestFrom('second', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('new', 'POST', '/api/portal/login', ['username' => 'second-admin', 'password' => $input['new_password']])->assertOk();
        $this->assertDatabaseHas('account_admin_events', ['user_id' => $id, 'action' => 'local_password_reset', 'reason' => $input['reason']]);
        $this->requestFrom('admin', 'GET', "/api/portal/accounts/$id/history")->assertOk()
            ->assertJsonPath('administration.data.0.action', 'local_password_reset')
            ->assertJsonPath('administration.data.0.reason', $input['reason'])
            ->assertJsonMissingPath('administration.data.0.password_hash');
        $this->requestFrom('member', 'GET', "/api/portal/accounts/$id/history")->assertForbidden();
        $this->requestFrom('admin', 'GET', "/api/portal/operations/activity?target_id=$id&action=local_password_reset")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.target_id', $id)->assertJsonMissingPath('data.0.password_hash');
        $this->requestFrom('member', 'GET', '/api/portal/operations/activity')->assertForbidden();
        Storage::fake('local');
        $this->requestFrom('admin', 'GET', '/api/portal/operations/database-health')->assertOk()->assertJsonPath('database.status', 'not_checked');
        $this->requestFrom('admin', 'POST', '/api/portal/operations/database-health')->assertOk()->assertJsonPath('database.status', 'healthy');
        $this->requestFrom('admin', 'GET', '/api/portal/operations/database-health')->assertOk()->assertJsonPath('database.status', 'healthy')->assertJsonPath('doran.status', 'not_checked');
        $this->requestFrom('member', 'POST', '/api/portal/operations/database-health')->assertForbidden();
        $this->artisan('portal:check-database')->expectsOutput('Database status: healthy.')->assertSuccessful();
        config(['app.development_portal' => false]);
        $this->artisan('portal:check-database')->assertFailed();
        config(['app.development_portal' => true]);
        $this->requestFrom('admin', 'GET', "/api/portal/operations/activity?source=authentication&target_id=$id&action=dev_password_reset")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.source', 'authentication')->assertJsonPath('data.0.actor_id', null);
    }

    public function test_portal_admin_can_change_local_password_and_revoke_sessions(): void
    {
        $this->setUpPortal();
        config(['app.development_password_change' => true]);
        $this->login('admin', 'sample-admin');
        $this->login('admin-second', 'sample-admin');
        $this->requestFrom('admin', 'PATCH', '/api/portal/account', ['name' => 'Development Operator'])->assertOk()->assertJsonPath('name', 'Development Operator');
        $this->requestFrom('admin-second', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', 'Development Operator');
        $this->requestFrom('admin', 'PATCH', '/api/portal/account', ['name' => 'Changed', 'role' => 'member'])->assertUnprocessable();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $endpoint = '/api/portal/account/password';
        $input = ['current_password' => self::PASSWORD, 'new_password' => 'new-synthetic-password'];
        $this->requestFrom('member', 'POST', $endpoint, $input)->assertForbidden();
        config(['app.development_password_change' => false]);
        $this->requestFrom('admin', 'POST', $endpoint, $input)->assertNotFound();
        config(['app.development_password_change' => true]);
        $this->requestFrom('admin', 'POST', $endpoint, ['current_password' => 'incorrect'] + $input)->assertUnprocessable();
        $this->requestFrom('admin', 'POST', $endpoint, $input)->assertNoContent();
        $this->requestFrom('admin-second', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('admin', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('admin-new', 'POST', '/api/portal/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertUnauthorized();
        $this->requestFrom('admin-new', 'POST', '/api/portal/login', ['username' => 'sample-admin', 'password' => $input['new_password']])->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk();
        $this->assertDatabaseHas('auth_audit_events', ['reason_code' => 'dev_password_changed']);
    }

    public function test_account_settings_follow_the_current_session_and_share_preferences_across_devices(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertForbidden();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('member-second', 'employee-one');
        $this->login('other', 'employee-two');
        $this->requestFrom('other', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $foreign = $this->requestFrom('other', 'GET', '/api/portal/account/devices')->assertOk()->json('current_device_id');

        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('account', '/api/portal/account');
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('username', 'employee-one')
            ->assertJsonMissingPath('password_hash');
        $this->requestFrom('member', 'PATCH', '/api/portal/account', ['name' => 'Synthetic Renamed', 'username' => 'fake'])->assertUnprocessable();
        $this->requestFrom('member', 'PATCH', '/api/portal/account', ['name' => 'Synthetic Renamed'])->assertUnprocessable();
        $this->requestFrom('member', 'PATCH', '/api/portal/account', ['name' => 'synthetic  employee'])
            ->assertOk()->assertJsonPath('name', 'synthetic  employee');
        $this->requestFrom('member-second', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', 'synthetic  employee');
        $this->requestFrom('other', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', 'Synthetic Employee');
        $preferences = '/api/portal/account/preferences';
        $this->requestFrom('member', 'GET', $preferences)->assertOk()->assertExactJson(['theme' => 'auto', 'language_code' => 'id']);
        $this->requestFrom('member', 'PUT', $preferences, ['theme' => 'dark'])->assertOk();
        $this->requestFrom('member-second', 'GET', $preferences)->assertOk()->assertExactJson(['theme' => 'dark', 'language_code' => 'id']);
        $this->requestFrom('member-second', 'PUT', $preferences, ['theme' => 'invalid'])->assertUnprocessable();
        $this->requestFrom('other', 'GET', $preferences)->assertOk()->assertJsonPath('theme', 'auto');
        $this->assertDatabaseCount('user_preferences', 1);

        $devices = '/api/portal/account/devices';
        $current = $this->requestFrom('member', 'GET', $devices)->assertOk()->assertJsonCount(2, 'devices')->json('current_device_id');
        $second = $this->requestFrom('member-second', 'GET', $devices)->assertOk()->json('current_device_id');
        $this->requestFrom('member', 'DELETE', "$devices/$current")->assertConflict();
        $this->requestFrom('member', 'DELETE', "$devices/$foreign")->assertNotFound();
        $this->requestFrom('member', 'DELETE', "$devices/$second")->assertNoContent();
        $this->requestFrom('member-second', 'PUT', $preferences, ['theme' => 'light'])->assertUnauthorized();
        $this->requestFrom('member', 'GET', '/api/portal/account/history')
            ->assertOk()->assertJsonFragment(['reason_code' => 'portal_device_revoked']);
        $this->requestFrom('member', 'POST', '/api/portal/account/logout-all', ['confirm' => false])->assertUnprocessable();
        $memberId = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $otherId = DB::table('auth_identities')->where('username', 'employee-two')->value('user_id');
        foreach ([$memberId, $otherId] as $id) {
            DB::table('personal_access_tokens')->insert([
                'tokenable_type' => User::class, 'tokenable_id' => $id,
                'name' => 'Synthetic token', 'token' => hash('sha256', 'synthetic-'.$id),
            ]);
        }
        $this->requestFrom('member', 'POST', '/api/portal/account/logout-all', ['confirm' => true])->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $memberId, 'tokenable_type' => User::class]);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $otherId, 'tokenable_type' => User::class]);
        $this->requestFrom('member', 'GET', $preferences)->assertUnauthorized();
        $this->requestFrom('other', 'GET', $preferences)->assertOk();
    }

    public function test_portal_profile_photo_replace_and_remove_keep_previous_photo_on_failure(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'GET', '/api/portal/account/photo')->assertForbidden();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $photo = '/api/portal/account/photo';
        $this->requestFrom('member', 'GET', $photo)->assertNotFound();
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('photo_url', null);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jWZ0AAAAASUVORK5CYII=', true);
        $this->requestFrom('member', 'POST', $photo, ['photo' => UploadedFile::fake()->createWithContent('portrait.png', $png)])->assertNoContent();
        $original = $this->requestFrom('member', 'GET', $photo)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')->getContent();
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('photo_url', url($photo));
        $this->requestFrom('member', 'POST', $photo, ['photo' => UploadedFile::fake()->createWithContent('invalid.txt', 'not an image')])->assertUnprocessable();
        $this->assertSame($original, $this->requestFrom('member', 'GET', $photo)->assertOk()->getContent());
        DB::table('portal_profile_photos')->update(['content_hash' => str_repeat('0', 64)]);
        $this->requestFrom('member', 'GET', $photo)->assertInternalServerError();
        $replacement = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a7XcAAAAASUVORK5CYII=', true);
        $this->requestFrom('member', 'POST', $photo, ['photo' => UploadedFile::fake()->createWithContent('replacement.png', $replacement)])->assertNoContent();
        $this->assertSame($replacement, $this->requestFrom('member', 'GET', $photo)->assertOk()->getContent());
        $this->requestFrom('member', 'DELETE', $photo)->assertNoContent();
        $this->requestFrom('member', 'DELETE', $photo)->assertNoContent();
        $this->requestFrom('member', 'GET', $photo)->assertNotFound();
    }
}
