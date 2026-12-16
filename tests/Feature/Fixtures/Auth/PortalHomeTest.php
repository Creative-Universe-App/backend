<?php

namespace Tests\Feature\Fixtures\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PortalHomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_and_private_destinations_check_the_current_account_and_role(): void
    {
        $this->getJson('/api/auth/home')->assertNotFound();
        config(['app.local_portal_fixture' => true]);
        $this->getJson('/api/auth/home')->assertUnauthorized();
        $this->getJson('/api/auth/home/modules/admin')->assertUnauthorized();
        $id = $this->admin();
        $this->getJson('/api/auth/home')->assertOk()->assertJsonPath('role', 'admin')->assertJsonPath('modules.admin', '/api/auth/home/modules/admin');
        $this->getJson('/api/auth/home/modules/admin')->assertOk();
        $this->getJson('/api/auth/home/modules/odcs')->assertNotFound();
        DB::table('user_roles')->where('user_id', $id)->update(['role' => 'member']);
        $this->getJson('/api/auth/home')->assertOk()->assertJsonPath('role', 'member')->assertJsonMissingPath('modules.admin');
        $this->getJson('/api/auth/home/modules/admin')->assertForbidden();
        DB::table('account_device_sessions')->where('user_id', $id)->update(['slot' => null, 'revoked_at' => now()]);
        $this->getJson('/api/auth/home')->assertUnauthorized();
        $this->getJson('/api/auth/home/modules/admin')->assertUnauthorized();
    }

    public function test_member_can_only_read_and_update_own_approved_profile_fields(): void
    {
        $id = $this->doran();
        $this->getJson('/api/auth/account')->assertUnauthorized();
        $this->getJson('/api/auth/home/modules/admin')->assertUnauthorized();
        DB::table('departments')->insert(['code' => 'fixture-general', 'name' => 'Fixture General']);
        $this->postJson('/api/auth/onboarding', [
            'name' => 'Fixture Candidate', 'department_code' => 'fixture-general', 'whatsapp_number' => '+1'.'202'.'555'.'0101',
        ])->assertOk();
        $other = DB::table('users')->insertGetId(['name' => 'Other Fixture']);
        $this->getJson('/api/auth/home')->assertOk()->assertJsonPath('modules.account', '/api/auth/account')->assertJsonMissingPath('modules.admin');
        $this->getJson('/api/auth/home/modules/admin')->assertForbidden();
        $this->getJson('/api/auth/account?user_id='.$other)->assertOk()->assertJsonPath('id', $id)
            ->assertJsonPath('username', 'fixture-original')->assertJsonMissingPath('password_hash')->assertJsonMissingPath('provider_subject');
        $this->patchJson('/api/auth/account', ['user_id' => $other, 'name' => 'Rejected', 'email' => 'changed@example.invalid'])->assertUnprocessable();
        $this->patchJson('/api/auth/account', ['name' => 'Updated Fixture'])->assertOk()->assertJsonPath('name', 'Updated Fixture');
        $this->assertDatabaseHas('users', ['id' => $other, 'name' => 'Other Fixture']);
        DB::table('user_roles')->where('user_id', $id)->update(['role' => 'creative_designer']);
        $this->patchJson('/api/auth/account', ['name' => 'Rejected'])->assertForbidden();
        $this->patchJson('/api/auth/account', ['whatsapp_number' => 'bad'])->assertUnprocessable();
        $number = '+1'.'202'.'555'.'0102';
        $this->patchJson('/api/auth/account', ['whatsapp_number' => $number])->assertOk()
            ->assertJsonPath('whatsapp_number', $number);
        DB::table('onboarding_states')->where('user_id', $id)->increment('session_generation');
        $this->getJson('/api/auth/account')->assertUnauthorized();
    }

    public function test_photo_is_private_and_invalid_replacement_keeps_the_previous_bytes(): void
    {
        $id = $this->doran();
        $url = '/api/auth/account/photo';
        $this->getJson($url)->assertUnauthorized();
        DB::table('departments')->insert(['code' => 'fixture-general', 'name' => 'Fixture General']);
        $this->postJson('/api/auth/onboarding', [
            'name' => 'Photo Fixture', 'department_code' => 'fixture-general', 'whatsapp_number' => '+1'.'202'.'555'.'0101',
        ])->assertOk();
        $this->getJson($url)->assertNotFound();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a7XcAAAAASUVORK5CYII=', true);
        $this->post($url, ['photo' => UploadedFile::fake()->createWithContent('image.png', $png)], ['Accept' => 'application/json'])->assertNoContent();
        $this->getJson('/api/auth/account')->assertOk()->assertJsonPath('photo_url', $url);
        $this->post($url, ['photo' => UploadedFile::fake()->createWithContent('pretend.png', '<svg/>')], ['Accept' => 'application/json'])->assertUnprocessable();
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($png, $response->getContent());
        $this->getJson($url.'/'.$id)->assertNotFound();
        $admin = $this->admin();
        $this->getJson('/api/auth/account')->assertOk()->assertJsonPath('id', $id);
        $this->postJson('/api/auth/onboarding/logout')->assertNoContent();
        $this->getJson('/api/auth/account')->assertOk()->assertJsonPath('id', $admin);
        $this->getJson($url.'?user_id='.$id)->assertNotFound();
        $this->deleteJson($url)->assertNoContent();
        $this->assertDatabaseHas('fixture_profile_photos', ['user_id' => $id]);
        $this->postJson('/api/auth/logout')->assertNoContent();
        $this->assertSame($id, $this->doran());
        $this->deleteJson($url)->assertNoContent();
        $this->getJson($url)->assertNotFound();
        $this->postJson('/api/auth/onboarding/logout')->assertNoContent();
        $this->getJson($url)->assertUnauthorized();
    }

    private function admin(): int
    {
        $id = DB::table('users')->insertGetId(['name' => 'Portal Fixture']);
        DB::table('auth_identities')->insert([
            'user_id' => $id, 'provider' => 'local', 'provider_subject' => 'portal-fixture',
            'username' => 'portal-fixture', 'password_hash' => Hash::make('fixture-only'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => 'admin', 'access_enabled' => true]);
        $this->postJson('/api/auth/login', ['username' => 'portal-fixture', 'password' => 'fixture-only'])->assertOk();

        return $id;
    }

    private function doran(): int
    {
        config(['app.local_portal_fixture' => true]);

        return $this->postJson('/api/auth/doran/login', ['username' => 'fixture-original', 'password' => 'fixture-only'])->assertOk()->json('id');
    }
}
