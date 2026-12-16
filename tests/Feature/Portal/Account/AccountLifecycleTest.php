<?php

namespace Tests\Feature\Portal\Account;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Support\InteractsWithDevelopmentPortal;

class AccountLifecycleTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_scheduled_suspension_revokes_sessions_and_only_verified_login_can_read_its_reason(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06 00:55:00 UTC'));
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $account = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $this->login('admin', 'sample-admin');
        $url = "/api/portal/accounts/$account/suspend";
        $this->requestFrom('admin', 'POST', $url, [])->assertUnprocessable();
        $suspend = ['reason' => 'Synthetic access review', 'end_date' => '2026-12-06'];
        $this->requestFrom('admin', 'POST', $url, $suspend)->assertNoContent();
        $this->requestFrom('admin', 'POST', $url, $suspend)->assertNoContent();
        $this->assertDatabaseCount('account_access_events', 1);
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('wrong', 'POST', '/api/portal/login', ['username' => 'employee-one', 'password' => 'incorrect'])
            ->assertUnauthorized()->assertJsonMissingPath('reason')->assertJsonMissingPath('resumes_at');

        $this->travelTo(CarbonImmutable::parse('2026-12-06 00:59:00 UTC'));
        $this->requestFrom('new', 'POST', '/api/portal/login', ['username' => 'employee-one', 'password' => self::PASSWORD])
            ->assertForbidden()->assertExactJson([
                'code' => 'account_suspended', 'reason' => 'Synthetic access review', 'resumes_at' => '2026-12-06T08:00:00+07:00',
            ]);
        $this->requestFrom('new', 'GET', '/api/portal/home')->assertUnauthorized();

        $this->travelTo(CarbonImmutable::parse('2026-12-06 01:00:00 UTC'));
        $this->login('new', 'employee-one');
        $this->requestFrom('new', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'member');
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->assertDatabaseCount('account_access_events', 2);
        $this->assertDatabaseHas('account_access_events', [
            'user_id' => $account, 'actor_id' => null, 'previous_status' => 'suspended',
            'new_status' => 'active', 'effective_at' => '2026-12-06 01:00:00',
        ]);
    }

    public function test_resign_and_reactivation_enforce_hierarchy_and_preserve_identity_and_memberships(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $agent = $this->submitCreative('agent', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->approve('admin', $agent, 'creative_designer')->assertOk();

        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => User::class, 'tokenable_id' => $agent,
            'name' => 'Synthetic token', 'token' => hash('sha256', 'synthetic-resigned-token'),
        ]);

        $this->requestFrom('manager', 'POST', "/api/portal/accounts/$manager/resign")->assertForbidden();
        $this->requestFrom('spv', 'POST', "/api/portal/accounts/$manager/resign")->assertForbidden();
        $this->requestFrom('spv', 'POST', "/api/portal/accounts/$agent/resign")->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $agent, 'tokenable_type' => User::class]);
        $this->requestFrom('spv', 'POST', "/api/portal/accounts/$agent/resign")->assertNoContent();
        $this->requestFrom('agent', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('agent-new', 'POST', '/api/portal/login', ['username' => 'employee-three', 'password' => self::PASSWORD])->assertForbidden();
        $this->assertDatabaseCount('account_admin_events', 1);
        $this->assertDatabaseHas('account_admin_events', ['action' => 'resigned', 'user_id' => $agent, 'actor_id' => $spv]);
        $this->assertSame(1, DB::table('creative_memberships')->where('user_id', $agent)->whereNotNull('ended_at')->count());

        $reactivate = "/api/portal/accounts/$agent/reactivate";
        $this->requestFrom('spv', 'POST', $reactivate, ['department_code' => 'creative', 'role' => 'manager'])->assertForbidden();
        $this->requestFrom('spv', 'POST', $reactivate, ['department_code' => 'demo-business', 'role' => 'creative_video'])->assertUnprocessable();
        $this->requestFrom('spv', 'POST', $reactivate, ['department_code' => 'creative', 'role' => 'creative_video'])->assertNoContent();
        $this->requestFrom('agent', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->travel(2)->minutes();
        $this->login('agent-new', 'employee-three');
        $this->requestFrom('agent-new', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('id', $agent)->assertJsonPath('role', 'creative_video');
        $this->assertSame(2, DB::table('creative_memberships')->where('user_id', $agent)->count());
        $this->assertDatabaseHas('creative_memberships', ['user_id' => $agent, 'role' => 'creative_video', 'ended_at' => null]);
        $this->assertDatabaseHas('account_admin_events', ['action' => 'reactivated', 'user_id' => $agent, 'actor_id' => $spv]);
    }

    public function test_creative_role_changes_obey_hierarchy_and_preserve_membership_history(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $agent = $this->submitCreative('agent', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->approve('admin', $agent, 'creative_designer')->assertOk();
        $change = "/api/portal/accounts/$agent/transfer";
        $input = ['department_code' => 'creative', 'role' => 'creative_video', 'reason' => 'Synthetic role change'];
        $this->requestFrom('agent', 'POST', $change, $input)->assertForbidden();
        $this->requestFrom('spv', 'POST', $change, ['role' => 'manager'] + $input)->assertForbidden();
        $this->requestFrom('admin', 'POST', $change, ['role' => 'spv'] + $input)->assertConflict();
        $this->requestFrom('spv', 'POST', $change, $input)->assertNoContent();
        $this->requestFrom('spv', 'POST', $change, $input)->assertNoContent();
        $this->requestFrom('agent', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'creative_video');
        $this->assertSame(1, DB::table('creative_memberships')->where('user_id', $agent)->where('role', 'creative_designer')->whereNotNull('ended_at')->count());
        $this->assertDatabaseHas('creative_memberships', ['user_id' => $agent, 'role' => 'creative_video', 'ended_at' => null]);
        $this->assertSame(1, DB::table('account_admin_events')->where('user_id', $agent)->where('action', 'department_transferred')->count());
    }

    public function test_department_transfers_change_live_access_and_end_hrd_grants_without_a_second_onboarding(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-two');
        $spv = $this->submitCreative('spv', 'employee-three');
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $member = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->requestFrom('spv', 'GET', '/api/portal/home')->assertOk()
            ->assertJsonPath('modules.design.destination', '/api/portal/odcs/design/requests')
            ->assertJsonMissingPath('modules.production_requests');
        $this->requestFrom('spv', 'GET', '/api/portal/forms/drafts')->assertOk();

        $this->requestFrom('member', 'PATCH', '/api/portal/account/department', ['department_code' => 'creative'])->assertUnprocessable();
        $this->requestFrom('member', 'GET', '/api/portal/account/departments')->assertOk()
            ->assertJsonCount(2, 'departments')->assertJsonMissing(['code' => 'creative'])->assertJsonMissing(['code' => 'demo-disabled']);
        $this->requestFrom('member', 'PATCH', '/api/portal/account/department', ['department_code' => 'demo-other'])->assertNoContent();
        $home = $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'member');
        $home->assertJsonPath('permissions', []);
        $home->assertJsonPath('modules.design.destination', '/api/portal/odcs/design/requests')
            ->assertJsonMissingPath('modules.creative_space');
        $this->requestFrom('member', 'GET', '/api/portal/creative-space/directory')->assertForbidden();
        $grant = "/api/portal/accounts/$member/assessment-hrd";
        $this->requestFrom('manager', 'PUT', $grant, ['granted' => true])->assertForbidden();
        $this->requestFrom('admin', 'PUT', $grant, ['granted' => true])->assertNoContent();
        $this->requestFrom('admin', 'PUT', $grant, ['granted' => true])->assertNoContent();
        $this->assertDatabaseCount('user_permissions', 1);
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('permissions', ['assessment.hrd']);

        $transfer = "/api/portal/accounts/$member/transfer";
        $this->requestFrom('manager', 'POST', $transfer, ['department_code' => 'creative', 'role' => 'spv', 'reason' => 'Synthetic transfer'])
            ->assertForbidden();
        $this->requestFrom('manager', 'POST', $transfer, ['department_code' => 'creative', 'role' => 'creative_designer', 'reason' => 'Synthetic transfer'])
            ->assertNoContent();
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('id', $member)
            ->assertJsonPath('role', 'creative_designer')->assertJsonPath('permissions', [])
            ->assertJsonPath('modules.creative_space.destination', '/api/portal/creative-space/directory')
            ->assertJsonMissingPath('modules.production_requests')->assertJsonMissingPath('modules.forms');
        $this->requestFrom('member', 'GET', '/api/portal/creative-space/directory')->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/forms/drafts')->assertForbidden();
        $this->requestFrom('manager', 'GET', '/api/portal/home')->assertOk()
            ->assertJsonPath('modules.forms.destination', '/api/portal/forms/drafts')
            ->assertJsonPath('modules.retail_branding.destination', '/api/portal/retail/stores')
            ->assertJsonPath('modules.retail_kv.destination', '/api/portal/retail/tasks');
        $this->assertSame(1, DB::table('user_permissions')->where('user_id', $member)->whereNotNull('ended_at')->count());
        $this->assertDatabaseMissing('creative_approval_requests', ['user_id' => $member]);
        $this->requestFrom('admin', 'PUT', $grant, ['granted' => true])->assertConflict();
        $this->requestFrom('member', 'PATCH', '/api/portal/account/department', ['department_code' => 'demo-business'])->assertForbidden();
        $this->requestFrom('member', 'GET', '/api/portal/account/departments')->assertForbidden();

        $this->requestFrom('manager', 'POST', $transfer, ['department_code' => 'demo-business', 'reason' => 'Synthetic return'])->assertNoContent();
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('id', $member)
            ->assertJsonPath('role', 'member')->assertJsonPath('permissions', [])
            ->assertJsonMissingPath('modules.creative_space')->assertJsonPath('modules.production_requests.destination', '/api/portal/odcs/production/requests');
        $this->requestFrom('member', 'GET', '/api/portal/creative-space/directory')->assertForbidden();
        $this->assertSame(1, DB::table('creative_memberships')->where('user_id', $member)->whereNotNull('ended_at')->count());
        $this->assertSame(3, DB::table('account_admin_events')->where('user_id', $member)->where('action', 'department_transferred')->count());
    }

    public function test_account_directory_and_detail_follow_management_hierarchy(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $agent = $this->submitCreative('agent', 'employee-two');
        $this->login('member', 'employee-three');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $member = DB::table('auth_identities')->where('username', 'employee-three')->value('user_id');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $agent, 'creative_designer')->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/accounts')->assertForbidden();
        $this->requestFrom('admin', 'GET', '/api/portal/accounts')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonMissingPath('data.0.whatsapp_number')->assertJsonMissingPath('data.0.email');
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?q=employee-three')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $member);
        $this->requestFrom('manager', 'GET', '/api/portal/accounts')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $agent);
        $this->requestFrom('manager', 'GET', "/api/portal/accounts/$member")->assertForbidden();
        $this->requestFrom('manager', 'GET', "/api/portal/accounts/$agent")->assertOk()
            ->assertJsonPath('account.whatsapp_number', '+12025550141')->assertHeader('Cache-Control', 'no-store, private');
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?role=member&department_code=demo-business&access_status=active')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $member);
        $this->requestFrom('manager', 'GET', '/api/portal/accounts?role=member')->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?access_status=unknown')->assertUnprocessable();
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$agent/suspend", ['reason' => 'Synthetic suspension'])->assertNoContent();
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?access_status=suspended')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $agent);
        DB::table('portal_account_restrictions')->where('user_id', $agent)->update(['resumes_at' => now()->subMinute()]);
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?access_status=suspended')->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?role=creative_designer&access_status=active')->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$agent/resign")->assertNoContent();
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?access_status=resigned')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $agent);
        $this->requestFrom('admin', 'GET', "/api/portal/accounts/$agent")->assertOk()->assertJsonPath('restriction.status', 'resigned');
        $this->requestFrom('manager', 'GET', "/api/portal/accounts/$member/history")->assertForbidden();
        $this->requestFrom('manager', 'GET', "/api/portal/accounts/$agent/history")->assertOk()
            ->assertJsonPath('administration.data.0.action', 'resigned')->assertJsonPath('administration.data.0.changes.previous_role', 'creative_designer')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->requestFrom('admin', 'GET', '/api/portal/accounts')->assertOk()->assertJsonPath('total', 3);
    }

    public function test_admin_can_revoke_another_account_sessions_with_reason(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('member-second', 'employee-one');
        $member = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $manager = $this->submitCreative('manager', 'employee-two');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $endpoint = "/api/portal/accounts/$member/revoke-sessions";
        $input = ['reason' => 'Synthetic security review'];
        $this->requestFrom('manager', 'POST', $endpoint, $input)->assertForbidden();
        $this->requestFrom('admin', 'POST', $endpoint, [])->assertUnprocessable();
        $this->requestFrom('admin', 'POST', $endpoint, $input)->assertNoContent();
        $this->requestFrom('admin', 'POST', $endpoint, $input)->assertNoContent();
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('member-second', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('manager', 'GET', '/api/portal/home')->assertOk();
        $event = DB::table('account_admin_events')->where('user_id', $member)->where('action', 'sessions_revoked')->sole();
        $this->assertSame($input['reason'], $event->reason);
        $this->assertSame(2, json_decode($event->changes, true)['devices_revoked']);
        $this->login('member-new', 'employee-one');
        $this->requestFrom('member-new', 'GET', '/api/portal/home')->assertOk();
    }

    public function test_admin_can_correct_non_creative_member_name_with_audited_reason(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $member = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $manager = $this->submitCreative('manager', 'employee-two');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $endpoint = "/api/portal/accounts/$member/name";
        $input = ['name' => 'Official New Name', 'reason' => 'Official name correction'];
        $this->requestFrom('member', 'PATCH', $endpoint, $input)->assertForbidden();
        $this->requestFrom('manager', 'PATCH', $endpoint, $input)->assertForbidden();
        $this->requestFrom('admin', 'PATCH', $endpoint, ['name' => $input['name']])->assertUnprocessable();
        $this->requestFrom('admin', 'PATCH', "/api/portal/accounts/$manager/name", $input)->assertConflict();
        $this->requestFrom('admin', 'PATCH', $endpoint, $input)->assertNoContent();
        $this->requestFrom('admin', 'PATCH', $endpoint, $input)->assertNoContent();
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', $input['name']);
        $event = DB::table('account_admin_events')->where('user_id', $member)->where('action', 'member_name_corrected')->sole();
        $this->assertSame('Official name correction', $event->reason);
        $this->assertSame(['name' => ['before' => 'Synthetic Employee', 'after' => $input['name']]], json_decode($event->changes, true));
        $this->requestFrom('admin', 'GET', "/api/portal/accounts/$member/history")->assertOk()
            ->assertJsonPath('administration.data.0.changes.name.after', $input['name'])
            ->assertJsonPath('administration.data.0.reason', $input['reason']);
    }
}
