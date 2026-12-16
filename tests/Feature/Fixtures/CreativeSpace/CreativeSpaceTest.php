<?php

namespace Tests\Feature\Fixtures\CreativeSpace;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CreativeSpaceTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/creative-space';

    public function test_directory_and_showcase_share_the_current_private_projection(): void
    {
        config(['app.local_portal_fixture' => true]);
        $viewer = $this->account();
        $member = $this->account();
        $outsider = $this->account(false);
        $this->getJson(self::URL.'/directory')->assertUnauthorized();
        $this->asMember($outsider)->getJson(self::URL.'/directory')->assertForbidden();
        $this->asMember($viewer)->getJson(self::URL.'/directory')->assertOk()->assertJsonCount(2, 'members');
        $this->getJson(self::URL."/showcase/$member")->assertExactJson(['member' => [
            'id' => $member, 'name' => 'Fixture Creative', 'job_title' => null, 'specializations' => [], 'photo_url' => null,
        ]]);
        DB::table('fixture_creative_profiles')->insert(['user_id' => $member, 'job_title' => 'Visual Designer', 'specializations' => '["branding"]']);
        $row = $this->getJson(self::URL.'/directory')->assertOk()->json('members.1');
        $this->assertSame('Visual Designer', $row['job_title']);
        $this->assertSame(['branding'], $row['specializations']);
        $this->getJson(self::URL."/showcase/$member")->assertExactJson(['member' => $row]);
        DB::table('users')->where('id', $member)->update(['department_id' => null]);
        $this->getJson(self::URL.'/directory')->assertOk()->assertJsonCount(1, 'members');
        $this->getJson(self::URL."/showcase/$member")->assertNotFound();
    }

    public function test_membership_history_retains_separate_intervals_on_the_same_account(): void
    {
        config(['app.local_portal_fixture' => true]);
        $viewer = $this->account();
        $member = $this->account();
        DB::table('creative_memberships')->where('user_id', $member)->update(['ended_at' => '2025-02-01 00:00:00']);
        $this->asMember($viewer)->getJson(self::URL."/showcase/$member")->assertNotFound();
        DB::table('creative_memberships')->insert(['user_id' => $member, 'role' => 'creative_designer', 'started_at' => '2025-04-01 00:00:00']);
        $this->getJson(self::URL."/showcase/$member")->assertOk()->assertJsonPath('member.id', $member);
        $this->getJson(self::URL."/membership-history/$member")->assertForbidden();
        $this->asMember($member)->getJson(self::URL."/membership-history/$member")->assertOk()
            ->assertJsonPath('user_id', $member)->assertJsonCount(2, 'periods')
            ->assertJsonPath('periods.0.ended_at', '2025-02-01 00:00:00')->assertJsonPath('periods.1.started_at', '2025-04-01 00:00:00')
            ->assertJsonPath('periods.1.ended_at', null);
    }

    public function test_photo_rechecks_current_membership_for_viewer_and_subject(): void
    {
        config(['app.local_portal_fixture' => true]);
        $viewer = $this->account();
        $member = $this->account();
        $outsider = $this->account(false);
        $url = self::URL."/showcase/$member/photo";
        $this->asMember($viewer)->getJson($url)->assertNotFound();
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jWZ0AAAAASUVORK5CYII=');
        DB::table('fixture_profile_photos')->insert(['user_id' => $member, 'mime_type' => 'image/png', 'encoded_contents' => base64_encode($image)]);
        $this->getJson(self::URL."/showcase/$member")->assertOk()->assertJsonPath('member.photo_url', $url);
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($image, $response->getContent());
        $this->asMember($outsider)->getJson($url)->assertForbidden();
        DB::table('creative_memberships')->where('user_id', $member)->update(['ended_at' => now()]);
        $this->asMember($viewer)->getJson($url)->assertNotFound();
        DB::table('creative_memberships')->where('user_id', $viewer)->update(['ended_at' => now()]);
        $this->getJson($url)->assertForbidden();
        config(['app.local_portal_fixture' => false]);
        $this->getJson(self::URL.'/directory')->assertNotFound();
    }

    private function account(bool $creative = true): int
    {
        $department = DB::table('departments')->where('code', 'creative')->value('id')
            ?? DB::table('departments')->insertGetId(['code' => 'creative', 'name' => 'Creative']);
        $id = DB::table('users')->insertGetId(['name' => 'Fixture Creative', 'email' => fake()->unique()->safeEmail(), 'department_id' => $creative ? $department : null]);
        DB::table('auth_identities')->insert(['user_id' => $id, 'provider' => 'doran', 'provider_subject' => 'space-'.$id, 'username' => 'space-'.$id]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => $creative ? 'creative_designer' : 'member', 'access_enabled' => true]);
        DB::table('onboarding_states')->insert(['user_id' => $id, 'status' => 'completed', 'session_generation' => 1, 'submitted_at' => now()]);
        if ($creative) {
            DB::table('creative_memberships')->insert(['user_id' => $id, 'role' => 'creative_designer', 'started_at' => '2025-01-01 00:00:00']);
        }

        return $id;
    }

    private function asMember(int $id): static
    {
        return $this->withSession(['doran_fixture_candidate_id' => $id, 'doran_fixture_generation' => 1]);
    }
}
