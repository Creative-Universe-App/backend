<?php

namespace Tests\Feature\Fixtures\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_noncreative_setup_enables_home_only_after_completion(): void
    {
        $id = $this->candidate();
        $this->getJson('/api/auth/onboarding')->assertOk()->assertJsonPath('state', 'incomplete');
        $this->getJson('/api/auth/home')->assertUnauthorized();
        $this->submit('unknown')->assertUnprocessable();
        $this->submit('fixture-general')->assertOk()->assertJsonPath('state', 'completed');
        $this->getJson('/api/auth/home')->assertOk()->assertJsonPath('role', 'member');
        $this->assertDatabaseHas('user_roles', ['user_id' => $id, 'role' => 'member', 'access_enabled' => true]);
    }

    public function test_creative_approval_checks_actor_and_applies_only_one_decision(): void
    {
        $id = $this->candidate();
        $url = "/api/auth/creative-approvals/$id/decision";
        $this->submit('creative')->assertOk()->assertJsonPath('state', 'pending');
        $this->submit('fixture-general')->assertOk()->assertJsonPath('state', 'pending');
        $this->getJson('/api/auth/home')->assertUnauthorized();
        $this->postJson($url, ['role' => 'creative_designer'])->assertUnauthorized();
        $this->admin();
        DB::table('user_roles')->where('role', 'admin')->update(['access_enabled' => false]);
        $this->postJson($url, ['role' => 'creative_designer'])->assertForbidden();
        DB::table('user_roles')->where('role', 'admin')->update(['access_enabled' => true]);
        $this->postJson($url, ['role' => 'admin'])->assertUnprocessable();
        $this->postJson($url, ['role' => 'creative_designer'])->assertOk();
        $this->postJson($url, ['role' => 'creative_video'])->assertConflict();
        $this->assertDatabaseCount('creative_approval_requests', 1);
        $this->assertDatabaseCount('creative_memberships', 1);
        $this->getJson('/api/auth/onboarding')->assertOk()->assertJsonPath('state', 'completed');
        $this->getJson('/api/auth/home')->assertOk()->assertJsonPath('role', 'creative_designer');
    }

    public function test_resign_preserves_history_and_reactivation_requires_a_fresh_login(): void
    {
        $id = $this->candidate();
        $this->submit('creative')->assertOk();
        $this->admin();
        $this->postJson("/api/auth/creative-approvals/$id/decision", ['role' => 'creative_designer'])->assertOk();
        $this->postJson("/api/auth/lifecycle/$id/resign")->assertNoContent();
        $this->getJson('/api/auth/home')->assertUnauthorized();
        $this->postJson("/api/auth/lifecycle/$id/resign")->assertConflict();
        $this->postJson("/api/auth/lifecycle/$id/reactivate", ['role' => 'creative_video'])->assertNoContent();
        $this->getJson('/api/auth/home')->assertUnauthorized();
        $this->assertDatabaseCount('creative_memberships', 2);
        $this->assertNotNull(DB::table('creative_memberships')->where('role', 'creative_designer')->value('ended_at'));
        $this->postJson('/api/auth/logout')->assertNoContent();
        $this->doran()->assertOk()->assertJsonPath('id', $id);
        $this->getJson('/api/auth/home')->assertOk()->assertJsonPath('role', 'creative_video');
    }

    public function test_first_rejection_purges_candidate_and_relogin_starts_over(): void
    {
        $id = $this->candidate();
        $this->submit('creative')->assertOk();
        $this->admin();
        $url = "/api/auth/creative-approvals/$id/decision";
        $this->postJson($url, ['decision' => 'rejected'])->assertNoContent();
        $this->postJson($url, ['decision' => 'rejected'])->assertNotFound();
        $this->getJson('/api/auth/onboarding')->assertUnauthorized();
        foreach (['auth_identities', 'auth_audit_events', 'onboarding_states', 'creative_approval_requests'] as $table) {
            $this->assertDatabaseMissing($table, ['user_id' => $id]);
        }
        $this->assertDatabaseMissing('users', ['id' => $id]);
        $this->postJson('/api/auth/logout')->assertNoContent();
        $this->assertNotSame($id, $this->doran()->assertOk()->json('id'));
        $this->getJson('/api/auth/onboarding')->assertOk()->assertJsonPath('state', 'incomplete');
    }

    public function test_pending_candidate_can_logout_but_cannot_use_private_routes(): void
    {
        $this->getJson('/api/auth/onboarding')->assertNotFound();
        $this->candidate();
        $this->submit('creative')->assertOk();
        $this->getJson('/api/auth/devices')->assertUnauthorized();
        $this->postJson('/api/auth/onboarding/logout')->assertNoContent();
        $this->getJson('/api/auth/onboarding')->assertUnauthorized();
        $this->doran()->assertOk()->assertJsonPath('state', 'pending');
    }

    public function test_membership_write_failure_leaves_request_pending_without_role(): void
    {
        $id = $this->candidate();
        $this->submit('creative')->assertOk();
        $this->admin();
        DB::unprepared("CREATE TEMP TRIGGER fixture_membership_failure BEFORE INSERT ON creative_memberships BEGIN SELECT RAISE(ABORT, 'synthetic membership failure'); END");
        try {
            $this->postJson("/api/auth/creative-approvals/$id/decision", ['role' => 'creative_designer'])->assertServerError();
        } finally {
            DB::unprepared('DROP TRIGGER fixture_membership_failure');
        }

        $this->assertDatabaseMissing('user_roles', ['user_id' => $id]);
        $this->assertDatabaseHas('creative_approval_requests', ['user_id' => $id, 'status' => 'pending']);
        $this->getJson('/api/auth/onboarding')->assertOk()->assertJsonPath('state', 'pending');
    }

    private function admin(): void
    {
        $id = DB::table('users')->insertGetId(['name' => 'Fixture Reviewer']);
        DB::table('auth_identities')->insert([
            'user_id' => $id, 'provider' => 'local', 'provider_subject' => 'fixture-reviewer',
            'username' => 'fixture-reviewer', 'password_hash' => Hash::make('fixture-only'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => 'admin', 'access_enabled' => true]);
        $this->postJson('/api/auth/login', ['username' => 'fixture-reviewer', 'password' => 'fixture-only'])->assertOk();
    }

    private function candidate(): int
    {
        config(['app.local_portal_fixture' => true]);
        foreach (['creative', 'fixture-general'] as $code) {
            DB::table('departments')->insert(['code' => $code, 'name' => $code]);
        }

        return $this->doran()->assertOk()->json('id');
    }

    private function doran()
    {
        return $this->postJson('/api/auth/doran/login', ['username' => 'fixture-original', 'password' => 'fixture-only']);
    }

    private function submit(string $department)
    {
        return $this->postJson('/api/auth/onboarding', [
            'name' => 'Fixture Candidate', 'department_code' => $department, 'whatsapp_number' => '+12025550101',
        ]);
    }
}
