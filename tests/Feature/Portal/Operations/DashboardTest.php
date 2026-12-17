<?php

namespace Tests\Feature\Portal\Operations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\InteractsWithDevelopmentPortal;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_leadership_design_supervision_is_read_only_and_consistent(): void
    {
        $this->setUpPortal();
        $leaders = [
            'manager' => $this->submitCreative('manager', 'employee-one'),
            'spv' => $this->submitCreative('spv', 'employee-two'),
        ];
        $designer = $this->submitCreative('designer', 'employee-three');
        $this->login('admin', 'sample-admin');
        foreach ($leaders as $role => $account) {
            $this->approve('admin', $account, $role)->assertOk();
        }
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $dashboard = '/api/portal/dashboard/leadership';
        $list = "$dashboard/design";
        foreach (array_keys($leaders) as $leader) {
            $this->requestFrom($leader, 'GET', $dashboard)->assertOk()->assertJsonPath('design.status', 'available')->assertJsonPath('design.total', 0);
            $this->requestFrom($leader, 'GET', $list)->assertOk()->assertJsonPath('total', 0);
        }
        $draft = DB::table('design_request_drafts')->insertGetId(['user_id' => $designer, 'create_key' => (string) Str::uuid(), 'initial_fingerprint' => str_repeat('a', 64), 'brief' => 'secret brief']);
        $id = DB::table('design_requests')->insertGetId(['draft_id' => $draft, 'designer_id' => $designer, 'category_code' => 'demo', 'status' => 'pending', 'target_date' => '2026-12-10', 'submitted_at' => now()]);
        DB::table('design_request_briefs')->insert(['design_request_id' => $id, 'version' => 1, 'author_id' => $designer, 'title' => 'Synthetic', 'brief' => 'secret brief', 'created_at' => now()]);
        $this->requestFrom('designer', 'GET', "/api/portal/odcs/design/requests/$id")->assertOk()->assertJsonPath('brief', 'secret brief');
        foreach (['video', 'photo'] as $kind) {
            $production = DB::table('production_requests')->insertGetId(['orderer_id' => $designer, 'created_by' => $designer, 'create_key' => (string) Str::uuid(), 'initial_fingerprint' => str_repeat('b', 64), 'kind' => $kind, 'status' => 'brief_review', 'created_at' => now(), 'submitted_at' => now()]);
            DB::table('production_request_briefs')->insert(['production_request_id' => $production, 'version' => 1, 'author_id' => $designer, 'details' => json_encode(['title' => 'Synthetic production']), 'created_at' => now()]);
            $this->requestFrom('manager', 'GET', "/api/portal/odcs/production/requests/$production")->assertOk();
            $this->requestFrom('spv', 'GET', "/api/portal/odcs/production/requests/$production")->assertNotFound();
        }
        $this->requestFrom('spv', 'GET', '/api/portal/odcs/production/requests')->assertOk()->assertJsonPath('total', 0);
        foreach (array_keys($leaders) as $leader) {
            $this->requestFrom($leader, 'GET', $dashboard)->assertOk()->assertJsonPath('design.total', 1)->assertJsonPath('design.destination', $list);
            $this->requestFrom($leader, 'GET', $list)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id)
                ->assertJsonMissingPath('data.0.brief')->assertJsonMissingPath('data.0.destination')->assertDontSee('secret brief');
            $this->requestFrom($leader, 'GET', "/api/portal/odcs/design/requests/$id")->assertNotFound();
            $this->requestFrom($leader, 'GET', '/api/portal/odcs/design/requests')->assertOk()->assertJsonPath('total', 0);
            $this->assertContains($this->requestFrom($leader, 'POST', "/api/portal/odcs/design/requests/$id/acc")->status(), [403, 404]);
        }
        $this->requestFrom('designer', 'GET', $list)->assertForbidden();
        $this->requestFrom('admin', 'GET', $list)->assertForbidden();
        DB::table('user_roles')->where('user_id', $leaders['manager'])->update(['role' => 'member']);
        $this->requestFrom('manager', 'GET', $list)->assertForbidden();
        $this->requestFrom('manager', 'GET', $dashboard)->assertForbidden();
        DB::listen(function ($event): void {
            if (str_contains($event->sql, 'design_requests')) {
                throw new RuntimeException('synthetic design failure');
            }
        });
        $this->requestFrom('spv', 'GET', $dashboard)->assertOk()->assertJsonPath('design.status', 'unavailable')->assertJsonPath('design.total', null)->assertDontSee('synthetic design failure');
    }

    public function test_leadership_dashboard_counts_only_current_agents_in_role_scope(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $agent = $this->submitCreative('agent', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->approve('admin', $agent, 'creative_designer')->assertOk();
        $url = '/api/portal/dashboard/leadership';
        $this->requestFrom('manager', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('leadership_dashboard', $url);
        $this->requestFrom('spv', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('leadership_dashboard', $url);
        $this->requestFrom('admin', 'GET', '/api/portal/home')->assertOk()->assertJsonMissingPath('leadership_dashboard');
        $this->requestFrom('agent', 'GET', '/api/portal/home')->assertOk()->assertJsonMissingPath('leadership_dashboard');
        $this->requestFrom('manager', 'GET', $url)->assertOk()->assertJsonPath('team.status', 'available')->assertJsonPath('team.active_agents', 1)
            ->assertJsonPath('approvals.pending', 0)->assertJsonPath('links.tickets', '/api/portal/support/tickets/summary')
            ->assertJsonPath('links.approvals', '/api/portal/creative-approvals');
        $this->requestFrom('spv', 'GET', $url)->assertOk()->assertJsonPath('team.active_agents', 1);
        $this->requestFrom('admin', 'GET', $url)->assertForbidden();
        $this->requestFrom('agent', 'GET', $url)->assertForbidden();
        DB::table('user_roles')->where('user_id', $agent)->update(['role' => 'creative_video']);
        DB::table('creative_memberships')->where('user_id', $agent)->update(['role' => 'creative_video']);
        $this->requestFrom('manager', 'GET', $url)->assertOk()->assertJsonPath('team.active_agents', 1);
        $this->requestFrom('spv', 'GET', $url)->assertOk()->assertJsonPath('team.active_agents', 0);
        DB::listen(function ($event): void {
            if (str_contains(strtolower($event->sql), 'count(') && str_contains($event->sql, 'creative_memberships')) {
                throw new RuntimeException('synthetic dashboard source failure');
            }
        });
        $this->requestFrom('spv', 'GET', $url)->assertOk()->assertJsonPath('team.status', 'unavailable')->assertJsonPath('team.active_agents', null)
            ->assertDontSee('synthetic dashboard source failure');
    }

    public function test_admin_dashboard_is_private_and_reports_independent_account_sources(): void
    {
        $this->setUpPortal();
        $this->login('admin', 'sample-admin');
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $url = '/api/portal/dashboard/admin';
        $this->requestFrom('member', 'GET', $url)->assertForbidden();
        $this->requestFrom('admin', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('admin_dashboard', $url);
        $this->requestFrom('admin', 'GET', $url)->assertOk()->assertJsonPath('accounts.status', 'available')
            ->assertJsonPath('accounts.active', 2)->assertJsonPath('approvals.pending', 0)
            ->assertJsonPath('links.tickets', '/api/portal/support/tickets/summary')
            ->assertJsonPath('links.health', '/api/portal/operations/database-health');
        DB::listen(function ($event): void {
            if (str_contains(strtolower($event->sql), 'count(') && str_contains($event->sql, 'creative_memberships')) {
                throw new RuntimeException('synthetic account count failure');
            }
        });
        $this->requestFrom('admin', 'GET', $url)->assertOk()->assertJsonPath('accounts.status', 'unavailable')
            ->assertJsonPath('accounts.active', null)->assertJsonPath('approvals.status', 'available')->assertJsonPath('approvals.pending', 0);
    }
}
