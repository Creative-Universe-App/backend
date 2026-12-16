<?php

namespace Tests\Feature\Portal\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\InteractsWithDevelopmentPortal;

class OnboardingTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_onboarding_accepts_reference_name_format_corrections_but_not_unrelated_names(): void
    {
        $this->setUpPortal();
        config(['app.development_doran_accounts.employee-one.name' => 'José O’Neil']);
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'GET', '/api/portal/onboarding')->assertOk()->assertJsonPath('name', 'José O’Neil');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', ['name' => 'Different Person'] + $this->profile('demo-business'))->assertUnprocessable();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', ['name' => 'josé no eil'] + $this->profile('demo-business'))->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', 'josé no eil');
    }

    public function test_non_creative_onboarding_is_idempotent_and_rotates_the_limited_session(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'GET', '/api/portal/onboarding')->assertOk()
            ->assertJsonFragment(['code' => 'demo-business'])->assertJsonMissing(['code' => 'demo-disabled']);
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertForbidden();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-disabled'))->assertUnprocessable();
        $limited = $this->browsers['member'];
        $originalRegistryToken = DB::table('account_device_sessions')->value('token_hash');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))
            ->assertOk()->assertJsonPath('state', 'completed');
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'member');
        $this->assertNotSame($limited[config('session.cookie')], $this->browsers['member'][config('session.cookie')]);
        $this->assertNotSame($originalRegistryToken, DB::table('account_device_sessions')->value('token_hash'));
        $this->browsers['obsolete'] = $limited;
        $this->requestFrom('obsolete', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->assertDatabaseCount('user_roles', 2);
        $this->assertSame(1, DB::table('user_roles')->where('role', 'member')->count());
        $this->assertDatabaseCount('creative_approval_requests', 0);
    }

    public function test_creative_approval_enforces_reviewer_scope_slot_and_atomicity(): void
    {
        $this->setUpPortal();
        $first = $this->submitCreative('first', 'employee-one');
        $second = $this->submitCreative('second', 'employee-two');
        $third = $this->submitCreative('third', 'employee-three');
        $this->requestFrom('first', 'GET', '/api/portal/home')->assertForbidden();
        $this->requestFrom('first', 'GET', '/api/portal/creative-approvals')->assertForbidden();
        $this->requestFrom('first', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertConflict();
        $this->requestFrom('first', 'POST', '/api/portal/onboarding', $this->profile('creative'))->assertOk();
        $this->assertDatabaseCount('creative_approval_requests', 3);
        $this->login('admin', 'sample-admin');
        $this->requestFrom('admin', 'GET', '/api/portal/creative-approvals')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonMissingPath('data.0.whatsapp_number');
        $this->requestFrom('admin', 'GET', "/api/portal/creative-approvals/$first")->assertOk()
            ->assertJsonPath('application.whatsapp_number', '+12025550141');
        $contextTicket = $this->requestFrom('admin', 'POST', '/api/portal/support/tickets', ['key' => (string) Str::uuid(), 'module' => 'portal', 'summary' => 'Application issue', 'description' => 'Synthetic details', 'context_applicant_id' => $first])->assertCreated()->json('id');
        $this->requestFrom('admin', 'GET', "/api/portal/support/tickets/$contextTicket")->assertOk()->assertJsonPath('context.available', true);

        DB::unprepared("CREATE TRIGGER reject_portal_membership BEFORE INSERT ON creative_memberships BEGIN SELECT RAISE(ABORT, 'synthetic portal membership failure'); END");
        $this->approve('admin', $first, 'manager')->assertInternalServerError();
        $this->assertDatabaseHas('creative_approval_requests', ['user_id' => $first, 'status' => 'pending']);
        $this->assertDatabaseMissing('user_roles', ['user_id' => $first]);
        $this->assertDatabaseMissing('auth_audit_events', ['user_id' => $first, 'reason_code' => 'creative_approved']);
        DB::unprepared('DROP TRIGGER reject_portal_membership');

        $old = $this->browsers['first'][config('session.cookie')];
        $this->approve('admin', $first, 'manager')->assertOk();
        $this->requestFrom('admin', 'GET', "/api/portal/support/tickets/$contextTicket")->assertOk()->assertJsonPath('context.available', false);
        $this->approve('admin', $first, 'manager')->assertConflict();
        $this->requestFrom('first', 'GET', '/api/portal/onboarding')->assertOk()->assertJsonPath('destination', '/api/portal/home');
        $this->assertNotSame($old, $this->browsers['first'][config('session.cookie')]);
        $this->requestFrom('first', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'manager');
        $this->requestFrom('first', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('creative_applications.pending_count', 2);
        $this->approve('first', $second, 'spv')->assertForbidden();
        $this->approve('admin', $second, 'manager')->assertConflict();
        $this->approve('admin', $second, 'spv')->assertOk();
        $this->approve('first', $third, 'creative_designer')->assertOk();
        $this->assertDatabaseCount('creative_memberships', 3);
        $this->requestFrom('third', 'GET', '/api/portal/creative-approvals')->assertForbidden();
        DB::table('creative_memberships')->where('user_id', $first)->update(['ended_at' => now()]);
        $this->requestFrom('first', 'GET', '/api/portal/creative-approvals')->assertForbidden();
    }

    public function test_first_rejection_removes_application_and_is_visible_only_to_its_waiting_session(): void
    {
        $this->setUpPortal();
        $candidate = $this->submitCreative('candidate', 'employee-one');
        $this->login('other', 'employee-two');
        $this->login('admin', 'sample-admin');
        $decision = '/api/portal/creative-approvals/'.$candidate.'/decision';
        $this->requestFrom('admin', 'POST', $decision, ['decision' => 'rejected'])->assertNoContent();
        $this->requestFrom('admin', 'POST', $decision, ['decision' => 'rejected'])->assertNotFound();
        foreach (['users', 'auth_identities', 'onboarding_states', 'creative_approval_requests', 'account_device_sessions', 'auth_audit_events'] as $table) {
            $this->assertDatabaseMissing($table, [$table === 'users' ? 'id' : 'user_id' => $candidate]);
        }
        $this->assertDatabaseCount('portal_onboarding_rejections', 1);
        $this->requestFrom('candidate', 'GET', '/api/portal/onboarding')->assertOk()->assertExactJson(['state' => 'rejected']);
        $this->requestFrom('candidate', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('other', 'GET', '/api/portal/onboarding')->assertOk()->assertJsonPath('state', 'onboarding_required');
        $this->requestFrom('anon', 'GET', '/api/portal/onboarding')->assertUnauthorized();
        $this->login('candidate', 'employee-one');
        $user = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $this->assertNotSame($candidate, $user);
        $this->requestFrom('candidate', 'GET', '/api/portal/onboarding')->assertOk()
            ->assertJsonPath('state', 'onboarding_required')->assertJsonPath('name', null);
        $this->assertDatabaseMissing('onboarding_states', ['user_id' => $user]);
    }

    public function test_onboarding_status_poll_does_not_cache_a_superseded_waiting_state(): void
    {
        $this->setUpPortal();
        $candidate = $this->submitCreative('candidate', 'employee-one');
        $url = '/api/portal/onboarding';
        $waiting = $this->requestFrom('candidate', 'GET', $url)->assertOk()->assertJsonPath('state', 'pending');
        $this->assertTrue($waiting->headers->hasCacheControlDirective('no-store'));
        $this->login('admin', 'sample-admin');
        $this->requestFrom('admin', 'POST', "/api/portal/creative-approvals/$candidate/decision", ['decision' => 'rejected'])->assertNoContent();
        $rejected = $this->requestFrom('candidate', 'GET', $url)->assertOk()->assertExactJson(['state' => 'rejected']);
        $this->assertTrue($rejected->headers->hasCacheControlDirective('no-store'));
    }
}
