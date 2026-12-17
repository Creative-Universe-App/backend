<?php

namespace Tests\Feature\Portal\ODCS\Design;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithDevelopmentPortal;
use Tests\TestCase;

class DesignWorkflowTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_design_drafts_are_private_versioned_and_preserve_unconfigured_selections(): void
    {
        $this->setUpPortal();
        $url = '/api/portal/odcs/design/drafts';
        $this->login('owner', 'employee-one');
        $this->requestFrom('owner', 'GET', $url)->assertForbidden();
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('outside', 'employee-two');
        $this->requestFrom('outside', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $payload = ['key' => (string) Str::uuid(), 'stage' => 'brief', 'category_code' => 'demo-social', 'designer_id' => 999];
        $draft = $this->requestFrom('owner', 'POST', $url, $payload)->assertCreated()->assertJsonPath('state', 'draft')
            ->assertJsonPath('selection_status.category', 'catalog_unconfigured')->assertJsonPath('selection_status.designer', 'unavailable')
            ->assertJsonPath('revision', 1)->json('id');
        $this->requestFrom('owner', 'POST', $url, $payload)->assertOk()->assertJsonPath('id', $draft);
        $this->requestFrom('owner', 'POST', $url, array_replace($payload, ['stage' => 'review']))->assertConflict();
        $this->requestFrom('outside', 'GET', "$url/$draft")->assertNotFound();
        $this->requestFrom('outside', 'PATCH', "$url/$draft", ['revision' => 1, 'brief' => 'Synthetic foreign edit'])->assertNotFound();
        $this->requestFrom('owner', 'PATCH', "$url/$draft", ['revision' => 1, 'reference_links' => ['ftp://example.invalid/reference']])->assertUnprocessable();
        $this->requestFrom('owner', 'PATCH', "$url/$draft", [
            'revision' => 1, 'stage' => 'review', 'brief' => 'Synthetic preserved brief', 'reference_links' => ['https://example.invalid/reference'],
            'mode' => 'manual', 'requested_date' => '2026-12-20',
        ])->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('category_code', 'demo-social');
        $this->requestFrom('owner', 'PATCH', "$url/$draft", ['revision' => 1, 'brief' => 'Synthetic stale edit'])->assertConflict();
        $this->requestFrom('owner', 'POST', '/api/portal/logout')->assertNoContent();
        $this->login('owner-reconnected', 'employee-one');
        $this->requestFrom('owner-reconnected', 'GET', "$url/$draft")->assertOk()->assertJsonPath('brief', 'Synthetic preserved brief')
            ->assertJsonPath('reference_links.0', 'https://example.invalid/reference')->assertJsonPath('requested_date', '2026-12-20');
        $this->requestFrom('outside', 'GET', $url)->assertOk()->assertJsonPath('total', 0);
        $this->assertDatabaseCount('design_request_drafts', 1);
        $this->assertDatabaseCount('fixture_design_requests', 0);
        $this->assertDatabaseCount('fixture_design_allocations', 0);
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_special_design_work_requires_a_grant_or_leader_and_keeps_milestone_history(): void
    {
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_external_categories' => ['souvenir']]);
        $url = '/api/portal/odcs/design/special';
        $external = ['key' => (string) Str::uuid(), 'kind' => 'external', 'title' => 'Synthetic external', 'brief' => 'Synthetic brief', 'category' => 'souvenir'];
        $this->requestFrom('designer', 'POST', $url, $external)->assertForbidden();
        $grant = "$url/external-categories/souvenir/$designer";
        $this->requestFrom('designer', 'PUT', $grant)->assertForbidden();
        $this->requestFrom('spv', 'PUT', $grant)->assertNoContent();
        $externalId = $this->requestFrom('designer', 'POST', $url, $external)->assertCreated()->json('id');
        $this->requestFrom('designer', 'POST', $url, $external)->assertOk()->assertJsonPath('id', $externalId);
        $this->requestFrom('owner', 'GET', "$url/$externalId")->assertNotFound();
        $this->requestFrom('designer', 'POST', "$url/$externalId/client-acc")->assertNoContent();
        $this->requestFrom('spv', 'DELETE', $grant)->assertNoContent();
        $this->requestFrom('designer', 'POST', $url, ['key' => (string) Str::uuid()] + $external)->assertForbidden();

        $big = ['key' => (string) Str::uuid(), 'kind' => 'big_project', 'title' => 'Synthetic project', 'brief' => 'Synthetic CEO direction'];
        $this->requestFrom('designer', 'POST', $url, $big)->assertForbidden();
        $project = $this->requestFrom('spv', 'POST', $url, $big)->assertCreated()->json('id');
        $this->requestFrom('designer', 'GET', "$url/$project")->assertNotFound();
        $milestones = "$url/$project/milestones";
        $first = ['title' => 'Concept', 'target' => '2026-12-18', 'designer_id' => $designer];
        $milestone = $this->requestFrom('spv', 'POST', $milestones, $first)->assertCreated()->json('id');
        $this->requestFrom('designer', 'GET', "$url/$project")->assertOk()->assertJsonPath('milestones.0.revision', 1);
        $changed = ['target' => '2026-12-19', 'revision' => 1, 'reason' => 'Synthetic clarification'] + $first;
        $this->requestFrom('spv', 'PUT', "$milestones/$milestone", $changed)->assertOk()->assertJsonPath('revision', 2);
        $this->requestFrom('spv', 'PUT', "$milestones/$milestone", $changed)->assertConflict();
        $this->requestFrom('spv', 'GET', "$url/$project")->assertOk()->assertJsonPath('milestones.0.history.0.target', '2026-12-18');
        $this->assertDatabaseCount('design_request_allocations', 0);
    }

    public function test_big_project_confirmation_consumes_shared_capacity_and_closure_requires_recorded_acc(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => ['holidays' => [], 'categories' => [
            'demo' => ['quadrant' => 2, 'minutes' => 300, 'revisions' => 1, 'designers' => [$designer]],
        ]]]);
        $root = '/api/portal/odcs/design';
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", ['key' => (string) Str::uuid(), 'designer_id' => $designer,
            'category_code' => 'demo', 'title' => 'Regular request', 'brief' => 'Synthetic', 'mode' => 'auto'])->assertCreated()->json('id');
        $estimate = "$root/drafts/$draft/estimate";
        $start = $this->requestFrom('owner', 'GET', $estimate)->assertOk()->json('earliest_date');
        $project = $this->requestFrom('spv', 'POST', "$root/special", ['key' => (string) Str::uuid(), 'kind' => 'big_project',
            'title' => 'Synthetic', 'brief' => 'Synthetic', 'requires_ceo_acc' => true])->assertCreated()->json('id');
        $url = "$root/special/$project";
        $milestone = $this->requestFrom('spv', 'POST', "$url/milestones", ['title' => 'Concept', 'designer_id' => $designer, 'target' => '2026-12-08'])->assertCreated()->json('id');
        $item = "$url/milestones/$milestone";
        $this->requestFrom('designer', 'POST', "$item/estimate", ['revision' => 1, 'minutes' => 360])->assertOk();
        $this->requestFrom('owner', 'GET', $estimate)->assertOk()->assertJsonPath('earliest_date', $start);
        $this->requestFrom('designer', 'POST', "$item/confirm", ['revision' => 2])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$item/confirm", ['revision' => 2])->assertOk();
        $this->requestFrom('owner', 'GET', $estimate)->assertOk()->assertJsonPath('earliest_date', '2026-12-08');
        $final = ['handoff_reference' => 'Synthetic softfile receipt'];
        $this->requestFrom('spv', 'POST', "$url/close", $final)->assertConflict();
        $this->requestFrom('spv', 'POST', "$url/ceo-decision", ['decision' => 'approved', 'reference' => 'Synthetic interim review'])->assertConflict();
        $this->requestFrom('spv', 'POST', "$item/finish", ['revision' => 3])->assertOk();
        $this->requestFrom('spv', 'POST', "$url/close", $final)->assertConflict();
        $this->requestFrom('designer', 'POST', "$url/ceo-decision", ['decision' => 'approved', 'reference' => 'Synthetic record'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$url/ceo-decision", ['decision' => 'approved', 'reference' => 'Synthetic record'])->assertNoContent();
        $this->requestFrom('spv', 'POST', "$url/close", $final)->assertNoContent();
        $this->requestFrom('spv', 'POST', "$url/close", $final)->assertNoContent();
        $this->requestFrom('spv', 'GET', $url)->assertOk()->assertJsonPath('status', 'completed');
        $this->requestFrom('spv', 'PUT', $item, ['revision' => 4, 'title' => 'Late change', 'reason' => 'Synthetic'])->assertConflict();
    }

    public function test_urgent_moves_only_after_leader_decision_within_same_quadrant(): void
    {
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => ['holidays' => [], 'categories' => [
            'urgent-demo' => ['quadrant' => 2, 'minutes' => 30, 'revisions' => 1, 'designers' => [$designer]],
        ]]]);
        $root = '/api/portal/odcs/design';
        foreach ([1, 2] as $item) {
            $draft = $this->requestFrom('owner', 'POST', "$root/drafts", ['key' => (string) Str::uuid(), 'designer_id' => $designer,
                'category_code' => 'urgent-demo', 'title' => "Synthetic $item", 'brief' => 'Synthetic brief', 'mode' => 'auto'])->assertCreated()->json('id');
            $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
            $this->requestFrom('designer', 'POST', "$root/requests/$id/acc")->assertOk();
        }
        $task = "$root/requests/$id";
        $url = "$task/urgent";
        $this->requestFrom('owner', 'POST', $url, ['reason' => 'Synthetic urgency'])->assertCreated();
        $this->requestFrom('designer', 'POST', "$task/start")->assertConflict();
        $decision = ['decision' => 'move', 'position' => 1, 'reason' => 'Synthetic reviewed impact'];
        $this->requestFrom('owner', 'POST', "$url/decision", $decision)->assertForbidden();
        $this->requestFrom('spv', 'POST', "$url/decision", $decision)->assertOk()->assertJsonCount(1, 'affected');
        $this->requestFrom('spv', 'POST', "$url/decision", $decision)->assertOk();
        $this->requestFrom('designer', 'POST', "$task/start")->assertOk();
    }

    public function test_urgent_decision_checks_role_then_payload_then_task(): void
    {
        $this->setUpDesignReviewTeam();
        $url = '/api/portal/odcs/design/requests/999/urgent/decision';

        $this->requestFrom('owner', 'POST', $url, [])->assertForbidden();
        $this->requestFrom('spv', 'POST', $url, [])->assertUnprocessable()->assertJsonValidationErrors(['decision', 'reason']);
        $this->requestFrom('spv', 'POST', $url, ['decision' => 'reject', 'reason' => 'Synthetic urgency'])->assertNotFound();
    }

    public function test_design_reassignment_preserves_snapshot_and_revokes_previous_participant(): void
    {
        $designer = $this->setUpDesignReviewTeam();
        $replacement = DB::table('auth_identities')->where('username', 'employee-two')->value('user_id');
        $root = '/api/portal/odcs/design';
        config(['app.development_design_calendar' => ['holidays' => [], 'categories' => [
            'demo' => ['quadrant' => 2, 'minutes' => 90, 'revisions' => 1, 'designers' => [$designer, $replacement]],
        ]]]);
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", ['key' => (string) Str::uuid(), 'designer_id' => $designer,
            'category_code' => 'demo', 'title' => 'Synthetic', 'brief' => 'Synthetic brief', 'mode' => 'auto'])->assertCreated()->json('id');
        $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
        $task = "$root/requests/$id";
        $conversation = $this->requestFrom('designer', 'POST', "$task/acc")->assertOk()->json('conversation_id');
        $this->requestFrom('designer', 'POST', "$task/start")->assertOk();
        $change = ['key' => (string) Str::uuid(), 'expected_designer' => $designer, 'designer_id' => $replacement, 'reason' => 'leave'];
        $this->requestFrom('owner', 'POST', "$task/reassign", $change)->assertForbidden();
        $this->requestFrom('spv', 'POST', "$task/reassign", $change)->assertOk()->assertJsonPath('designer_id', $replacement);
        $this->requestFrom('spv', 'POST', "$task/reassign", $change)->assertOk();
        $this->assertDatabaseCount('design_reassignments', 1);
        $this->assertDatabaseHas('design_requests', ['id' => $id, 'designer_id' => $replacement, 'status' => 'queued', 'accepted_minutes' => 90, 'first_started_at' => null]);
        $this->assertDatabaseHas('design_work_sessions', ['design_request_id' => $id, 'designer_id' => $designer, 'end_reason' => 'reassigned']);
        $this->assertSame(90, (int) DB::table('design_request_allocations')->where('design_request_id', $id)->sum('minutes'));
        $this->requestFrom('designer', 'GET', "/api/portal/messages/conversations/$conversation/messages")->assertNotFound();
        $this->requestFrom('spv', 'POST', "$task/start")->assertOk();
        $this->assertDatabaseHas('design_work_sessions', ['design_request_id' => $id, 'active_designer_id' => $replacement]);
    }

    public function test_design_capacity_counts_pending_briefs_and_revalidates_manual_target_at_acc(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $this->setUpPortal();
        $designer = $this->submitCreative('designer', 'employee-two');
        $this->login('owner', 'employee-one');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $manager = $this->submitCreative('manager', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $this->approve('admin', $manager, 'manager')->assertOk();
        $root = '/api/portal/odcs/design';
        $makeDraft = function (string $category, string $mode, ?string $date = null) use ($root, $designer): int {
            return $this->requestFrom('owner', 'POST', "$root/drafts", [
                'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => $category,
                'title' => 'Synthetic Design', 'brief' => 'Synthetic brief', 'mode' => $mode, 'requested_date' => $date,
            ])->assertCreated()->json('id');
        };
        $manual = $makeDraft('demo-low', 'manual', '2026-12-04');
        $this->requestFrom('owner', 'GET', "$root/drafts/$manual/estimate")->assertServiceUnavailable();
        config(['app.development_design_calendar' => [
            'holidays' => ['2026-12-07'], 'unavailable' => [$designer => ['2026-12-08']],
            'categories' => [
                'demo-low' => ['quadrant' => 3, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]],
                'demo-high' => ['quadrant' => 1, 'minutes' => 360, 'revisions' => 2, 'designers' => [$designer]],
                'demo-long' => ['quadrant' => 3, 'minutes' => 300, 'revisions' => 2, 'designers' => [$designer]],
            ],
        ]]);
        $this->requestFrom('manager', 'GET', "$root/drafts/$manual/estimate")->assertNotFound();
        $this->requestFrom('owner', 'GET', "$root/drafts/$manual/estimate")->assertOk()
            ->assertExactJson(['earliest_date' => '2026-12-04', 'manual_feasible' => true]);
        $low = $this->requestFrom('owner', 'POST', "$root/drafts/$manual/submit", ['revision' => 1])->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', "$root/drafts/$manual/submit", ['revision' => 1])->assertOk()->assertJsonPath('id', $low);
        $this->requestFrom('owner', 'PATCH', "$root/drafts/$manual", ['revision' => 1, 'brief' => 'Modified'])->assertConflict();
        $priority = $makeDraft('demo-high', 'auto');
        $high = $this->requestFrom('owner', 'POST', "$root/drafts/$priority/submit", ['revision' => 1])->assertCreated()->json('id');
        $this->assertDatabaseCount('design_request_allocations', 0);
        $this->requestFrom('manager', 'GET', "$root/requests/$low")->assertNotFound();
        $this->requestFrom('manager', 'GET', "$root/requests")->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('designer', 'GET', "$root/requests?status=pending")->assertOk()->assertJsonPath('total', 2);
        $this->requestFrom('designer', 'POST', "$root/requests/$low/acc")->assertUnprocessable()->assertJsonPath('earliest_date', '2026-12-05');
        $this->assertDatabaseCount('design_request_allocations', 0);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseHas('design_requests', ['id' => $low, 'status' => 'pending']);
        $this->requestFrom('designer', 'POST', "$root/requests/$high/acc")->assertOk()->assertJsonPath('status', 'queued');
        $this->requestFrom('designer', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('active_work.0.id', $high)->assertJsonPath('active_work.0.module', 'design');
        $this->requestFrom('owner', 'GET', '/api/portal/home')->assertOk()->assertJsonCount(0, 'active_work');
        $this->requestFrom('owner', 'PATCH', "$root/requests/$low/target", ['requested_date' => '2026-12-05'])->assertOk();
        $accepted = $this->requestFrom('designer', 'POST', "$root/requests/$low/acc")->assertOk()->assertJsonPath('status', 'queued')->json('conversation_id');
        $this->requestFrom('designer', 'POST', "$root/requests/$low/acc")->assertOk()->assertJsonPath('conversation_id', $accepted);
        $this->assertDatabaseHas('design_request_allocations', ['design_request_id' => $low, 'work_date' => '2026-12-04', 'minutes' => 60]);
        $this->assertDatabaseHas('design_request_allocations', ['design_request_id' => $low, 'work_date' => '2026-12-05', 'minutes' => 60]);
        $url = "$root/requests/$low/target-changes";
        $change = ['key' => (string) Str::uuid(), 'requested_date' => '2026-12-09', 'reason' => 'Synthetic deadline change'];
        $this->requestFrom('designer', 'POST', $url, $change)->assertForbidden();
        $request = $this->requestFrom('owner', 'POST', $url, $change)->assertCreated()->assertJsonPath('status', 'pending')
            ->assertJsonPath('previous_target', '2026-12-05')->json('id');
        $this->requestFrom('owner', 'POST', $url, $change)->assertOk()->assertJsonPath('id', $request);
        $this->requestFrom('owner', 'POST', $url, array_replace($change, ['reason' => 'Different reason']))->assertConflict();
        $this->requestFrom('owner', 'POST', $url, array_replace($change, ['key' => (string) Str::uuid()]))->assertConflict();
        $this->assertDatabaseHas('design_requests', ['id' => $low, 'status' => 'queued', 'target_date' => '2026-12-05']);
        $decision = "$url/$request/decision";
        $this->requestFrom('designer', 'POST', $decision, ['decision' => 'approved'])->assertForbidden();
        $this->requestFrom('manager', 'POST', $decision, ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->requestFrom('manager', 'POST', $decision, ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->requestFrom('manager', 'POST', $decision, ['decision' => 'rejected'])->assertConflict();
        $this->assertDatabaseHas('design_requests', ['id' => $low, 'status' => 'queued', 'target_date' => '2026-12-09']);
        $this->assertDatabaseHas('design_target_changes', ['id' => $request, 'decided_by' => $manager, 'previous_target' => '2026-12-05', 'requested_date' => '2026-12-09']);
        $earlier = array_replace($change, ['key' => (string) Str::uuid(), 'requested_date' => '2026-12-04']);
        $earlierId = $this->requestFrom('owner', 'POST', $url, $earlier)->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', "$url/$earlierId/decision", ['decision' => 'approved'])->assertConflict();
        $this->requestFrom('manager', 'POST', "$url/$earlierId/decision", ['decision' => 'rejected'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertDatabaseHas('design_requests', ['id' => $low, 'target_date' => '2026-12-09']);
        $this->assertSame(2, DB::table('design_request_allocations')->where('design_request_id', $low)->count());
        $long = $makeDraft('demo-long', 'manual', '2026-12-08');
        $this->requestFrom('owner', 'GET', "$root/drafts/$long/estimate")->assertOk()
            ->assertExactJson(['earliest_date' => '2026-12-09', 'manual_feasible' => false]);
        $this->assertDatabaseCount('conversations', 2);
        $this->assertDatabaseCount('fixture_design_requests', 0);
    }

    public function test_design_return_releases_simulated_capacity_and_acc_checks_the_brief_version(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $this->setUpPortal();
        $designer = $this->submitCreative('designer', 'employee-two');
        $manager = $this->submitCreative('manager', 'employee-three');
        $this->login('owner', 'employee-one');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $this->approve('admin', $manager, 'manager')->assertOk();
        config(['app.development_design_calendar' => [
            'holidays' => [], 'categories' => ['demo' => ['quadrant' => 2, 'minutes' => 300, 'revisions' => 1, 'designers' => [$designer]]],
        ]]);
        $root = '/api/portal/odcs/design';
        $payload = [
            'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => 'demo',
            'title' => 'Initial title', 'brief' => 'Initial brief', 'mode' => 'auto', 'reference_links' => ['https://example.test/design'],
        ];
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", $payload)->assertCreated()->json('id');
        $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
        $next = $this->requestFrom('owner', 'POST', "$root/drafts", array_replace($payload, ['key' => (string) Str::uuid()]))->assertCreated()->json('id');
        $this->requestFrom('owner', 'GET', "$root/drafts/$next/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-05');
        $return = ['brief_version' => 1, 'reason' => 'Clarify the deliverable'];
        $this->requestFrom('owner', 'POST', "$root/requests/$id/return", $return)->assertForbidden();
        $this->requestFrom('designer', 'POST', "$root/requests/$id/return", $return)->assertOk()->assertJsonPath('status', 'returned');
        $this->requestFrom('designer', 'POST', "$root/requests/$id/return", $return)->assertOk();
        $this->requestFrom('owner', 'GET', "$root/drafts/$next/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-04');
        $this->assertDatabaseCount('design_request_allocations', 0);
        $this->assertDatabaseCount('conversations', 0);

        $changes = ['brief_version' => 1, 'title' => 'Updated title', 'brief' => 'Updated brief'];
        $this->requestFrom('owner', 'POST', "$root/requests/$id/resubmit", $changes)->assertOk()->assertJsonPath('brief_version', 2)
            ->assertJsonPath('reference_links.0', 'https://example.test/design');
        $this->requestFrom('owner', 'POST', "$root/requests/$id/resubmit", $changes)->assertOk()->assertJsonPath('brief_version', 2);
        $this->requestFrom('designer', 'POST', "$root/requests/$id/acc", ['brief_version' => 1])->assertConflict();
        $this->requestFrom('designer', 'POST', "$root/requests/$id/acc", ['brief_version' => 2])->assertOk()->assertJsonPath('status', 'queued');
        $this->requestFrom('admin', 'GET', "$root/requests/$id/briefs")->assertNotFound();
        $this->requestFrom('designer', 'GET', "$root/requests/$id/briefs")->assertOk()->assertJsonPath('data.0.brief', 'Updated brief')
            ->assertJsonPath('data.1.brief', 'Initial brief');
        $this->requestFrom('owner', 'GET', "$root/requests/$id/history")->assertOk()->assertJsonPath('total', 4)
            ->assertJsonPath('data.2.reason', 'Clarify the deliverable');
        $this->assertDatabaseCount('conversations', 1);
        $group = DB::table('design_requests')->where('id', $id)->value('conversation_id');
        $messages = "/api/portal/messages/conversations/$group/messages";
        $inbox = '/api/portal/notifications';
        $notice = DB::table('notifications')->where(['type' => 'design_brief_ready', 'target' => (string) $id])->latest('id')->value('id');
        $this->assertSame(2, DB::table('notifications')->where(['type' => 'design_brief_ready', 'target' => (string) $id])->count());
        $this->requestFrom('designer', 'POST', "$inbox/$notice/open")->assertOk()->assertJsonPath('destination', "$root/requests/$id");
        $this->requestFrom('admin', 'POST', "$inbox/$notice/open")->assertNotFound();
        $payload = ['client_send_id' => (string) Str::uuid(), 'body' => 'Synthetic Design discussion'];
        $this->requestFrom('admin', 'POST', $messages, $payload)->assertNotFound();
        $sent = $this->requestFrom('owner', 'POST', $messages, $payload)->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', $messages, $payload)->assertOk()->assertJsonPath('id', $sent);
        $this->requestFrom('designer', 'GET', $messages)->assertOk()->assertJsonPath('data.0.id', $sent);
        $this->requestFrom('admin', 'GET', $messages)->assertOk()->assertJsonPath('data.0.id', $sent);
        $this->requestFrom('designer', 'GET', '/api/portal/messages/conversations')->assertOk()->assertJsonFragment(['type' => 'design']);
        $this->assertDatabaseCount('messages', 1);
        $this->assertSame(1, DB::table('notifications')->where(['type' => 'design_message', 'target' => (string) $group])->count());

        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$designer/transfer", [
            'department_code' => 'demo-business', 'reason' => 'Synthetic departure',
        ])->assertNoContent();
        $review = DB::table('notifications')->where('type', 'design_assignment_review_required')->sole();
        $this->assertDatabaseHas('notification_recipients', ['notification_id' => $review->id, 'user_id' => $manager]);
        $this->requestFrom('manager', 'POST', "$inbox/$review->id/open")->assertOk()
            ->assertJsonPath('destination', '/api/portal/dashboard/leadership/design');
        $this->requestFrom('owner', 'POST', "$inbox/$review->id/open")->assertNotFound();
        $this->assertDatabaseHas('design_requests', ['id' => $id, 'status' => 'queued', 'designer_id' => $designer]);
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$designer/transfer", [
            'department_code' => 'demo-business', 'reason' => 'Synthetic departure',
        ])->assertNoContent();
        $this->assertSame(1, DB::table('notifications')->where('type', 'design_assignment_review_required')->count());
        $this->requestFrom('designer', 'GET', $messages)->assertNotFound();
        $this->requestFrom('designer', 'GET', "$root/requests/$id")->assertNotFound();
        $this->requestFrom('designer', 'POST', "$inbox/$notice/open")->assertNotFound()->assertJsonPath('code', 'target_unavailable');
        $this->requestFrom('owner', 'GET', $messages)->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('owner', 'POST', $messages, array_replace($payload, ['client_send_id' => (string) Str::uuid()]))->assertForbidden();
    }

    public function test_design_work_timer_and_spv_revisions_preserve_the_first_delivery_sla(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => [
            'holidays' => [], 'categories' => [
                'demo-long' => ['quadrant' => 1, 'minutes' => 480, 'revisions' => 1, 'designers' => [$designer]],
                'demo-short' => ['quadrant' => 2, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]],
            ],
        ]]);
        $root = '/api/portal/odcs/design';
        $queue = function (string $category) use ($root, $designer): string {
            $draft = $this->requestFrom('owner', 'POST', "$root/drafts", [
                'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => $category,
                'title' => 'Synthetic work', 'brief' => 'Synthetic work scope', 'mode' => 'auto',
            ])->assertCreated()->json('id');
            $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
            $task = "$root/requests/$id";
            $this->requestFrom('designer', 'POST', "$task/acc")->assertOk();

            return $task;
        };
        $first = $queue('demo-long');
        $second = $queue('demo-short');
        $firstId = (int) basename($first);
        $this->requestFrom('owner', 'POST', "$first/start")->assertForbidden();
        $this->requestFrom('designer', 'POST', "$second/start")->assertConflict();
        $this->requestFrom('designer', 'POST', "$first/start")->assertOk()->assertJsonPath('sla_due_at', '2026-12-05 03:00:00');
        $this->requestFrom('designer', 'POST', "$first/start")->assertOk();
        $this->assertDatabaseCount('design_work_sessions', 1);

        $this->travel(1)->hour();
        $output = ['key' => (string) Str::uuid(), 'output' => 'Synthetic unpublished output'];
        $this->requestFrom('designer', 'POST', "$first/outputs", $output)->assertCreated()->assertJsonPath('status', 'spv_review')
            ->assertJsonPath('first_delivered_at', null);
        $this->requestFrom('designer', 'POST', "$first/outputs", $output)->assertOk()->assertJsonPath('output_version', 1);
        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('spv', 'GET', "$first/outputs")->assertOk()->assertJsonPath('total', 1);
        $secondDue = $this->requestFrom('designer', 'POST', "$second/start")->assertOk()->json('sla_due_at');
        $this->requestFrom('admin', 'POST', "$first/review-spv", ['version' => 1, 'decision' => 'approve'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$first/review-spv", ['version' => 1, 'decision' => 'revise', 'reason' => 'Clarify typography'])
            ->assertOk()->assertJsonPath('status', 'spv_revision')->assertJsonPath('first_delivered_at', null);
        $this->requestFrom('designer', 'GET', "$second/timing")->assertOk()->assertJsonPath('status', 'paused')
            ->assertJsonPath('sla_due_at', $secondDue)->assertJsonPath('work_sessions.data.0.trigger_design_id', $firstId);
        $this->requestFrom('designer', 'POST', "$second/start")->assertConflict();
        $this->requestFrom('designer', 'POST', "$first/start")->assertOk()->assertJsonPath('sla_due_at', '2026-12-05 03:00:00');
        $this->requestFrom('designer', 'POST', "$first/outputs", ['key' => (string) Str::uuid(), 'output' => 'Synthetic corrected output'])
            ->assertCreated()->assertJsonPath('output_version', 2);
        $this->requestFrom('spv', 'POST', "$first/review-spv", ['version' => 1, 'decision' => 'approve'])->assertConflict();
        $this->requestFrom('spv', 'POST', "$first/review-spv", ['version' => 2, 'decision' => 'approve'])->assertOk()
            ->assertJsonPath('status', 'orderer_review')->assertJsonPath('first_delivered_version', 2)->assertJsonPath('sla_met', true);
        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.version', 2);
        $this->requestFrom('designer', 'POST', "$second/start")->assertOk()->assertJsonPath('sla_due_at', $secondDue);
        $this->assertSame(1, DB::table('design_work_sessions')->whereNotNull('active_designer_id')->count());

        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()
            ->assertJsonPath('data.0.orderer_due_at', '2026-12-05 02:00:00');
        $minor = ['version' => 2, 'decision' => 'revise', 'revision_kind' => 'minor', 'reason' => 'Adjust spacing'];
        $this->requestFrom('designer', 'POST', "$first/review-orderer", $minor)->assertNotFound();
        $this->requestFrom('owner', 'POST', "$first/review-orderer", ['version' => 1] + $minor)->assertNotFound();
        $this->requestFrom('owner', 'POST', "$first/review-orderer", array_diff_key($minor, ['revision_kind' => true]))->assertUnprocessable();
        $this->requestFrom('owner', 'POST', "$first/review-orderer", $minor)->assertOk()->assertJsonPath('status', 'minor_estimate')
            ->assertJsonPath('first_delivered_version', 2);
        $this->requestFrom('owner', 'POST', "$first/review-orderer", $minor)->assertOk();
        $this->requestFrom('owner', 'POST', "$first/review-orderer", ['reason' => 'Changed request'] + $minor)->assertConflict();
        $this->requestFrom('designer', 'GET', "$first/outputs")->assertOk()->assertJsonPath('data.0.orderer_outcome', 'minor_in_quota');
        $this->assertDatabaseCount('design_orderer_reviews', 1);
        $this->assertDatabaseHas('notifications', ['event_key' => "design:$firstId:2:design_output_decided", 'target' => (string) $firstId]);

        $estimate = ['version' => 2, 'minutes' => 600, 'can_split' => true];
        $this->requestFrom('owner', 'POST', "$first/estimate-minor", $estimate)->assertForbidden();
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", ['version' => 1] + $estimate)->assertConflict();
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", ['can_split' => false] + $estimate)->assertConflict();
        $revisionId = $this->requestFrom('designer', 'POST', "$first/estimate-minor", $estimate)->assertCreated()
            ->assertJsonPath('planned_start_date', '2026-12-04')->assertJsonPath('estimated_date', '2026-12-07')->json('id');
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", $estimate)->assertOk()->assertJsonPath('id', $revisionId);
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", ['minutes' => 90] + $estimate)->assertConflict();
        $this->assertDatabaseHas('design_revision_allocations', ['revision_id' => $revisionId, 'work_date' => '2026-12-05', 'minutes' => 180]);
        $this->requestFrom('designer', 'POST', "$first/start")->assertConflict();

        $this->requestFrom('designer', 'POST', "$second/outputs", ['key' => (string) Str::uuid(), 'output' => 'Second result'])->assertCreated();
        $approve = ['version' => 1, 'decision' => 'approve'];
        $this->requestFrom('spv', 'POST', "$second/review-spv", $approve)->assertOk();
        $third = $queue('demo-long');
        $this->requestFrom('designer', 'POST', "$third/start")->assertConflict();
        $this->requestFrom('designer', 'POST', "$first/start")->assertOk()->assertJsonPath('sla_due_at', '2026-12-05 03:00:00');
        $this->requestFrom('designer', 'GET', "$first/timing")->assertOk()->assertJsonPath('work_sessions.data.0.kind', 'orderer_revision')
            ->assertJsonPath('work_sessions.data.0.revision_id', $revisionId);
        $this->requestFrom('designer', 'POST', "$first/outputs", ['key' => (string) Str::uuid(), 'output' => 'Minor result'])->assertCreated()
            ->assertJsonPath('output_version', 3);
        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()->assertJsonPath('data.0.version', 2);
        $this->requestFrom('spv', 'POST', "$first/review-spv", ['version' => 3] + $approve)->assertOk()->assertJsonPath('first_delivered_version', 2);
        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()->assertJsonPath('data.1.resolved_output_version', 3);
        $this->requestFrom('owner', 'POST', "$first/review-orderer", ['version' => 3] + $minor)->assertOk()->assertJsonPath('status', 'replacement');
        $this->requestFrom('designer', 'GET', "$first/outputs")->assertOk()->assertJsonPath('data.0.orderer_outcome', 'minor_over_quota');
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", ['version' => 3] + $estimate)->assertConflict();

        $this->requestFrom('designer', 'POST', "$third/start")->assertOk();
        $this->requestFrom('designer', 'POST', "$third/outputs", ['key' => (string) Str::uuid(), 'output' => 'Third result',
            'file' => UploadedFile::fake()->createWithContent('synthetic.txt', 'Private design content')])->assertCreated();
        $this->requestFrom('owner', 'GET', "$third/outputs/1/file")->assertNotFound();
        $this->requestFrom('spv', 'POST', "$third/review-spv", $approve)->assertOk();
        $file = $this->requestFrom('owner', 'GET', "$third/outputs/1/file")->assertOk();
        $this->assertSame('Private design content', $file->getContent());
        $this->requestFrom('owner', 'POST', "$third/review-orderer", $approve)->assertOk()->assertJsonPath('status', 'handoff');
        $this->travel(24)->hours();
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', "$second/review-orderer", $approve)->assertConflict();
        $this->requestFrom('owner', 'GET', "$second/timing")->assertOk()->assertJsonPath('status', 'orderer_review');
        $this->requestFrom('owner', 'POST', "$third/review-orderer", $approve)->assertOk()->assertJsonPath('status', 'handoff');
        $this->assertDatabaseCount('design_orderer_reviews', 3);
        $this->requestFrom('owner', 'POST', "$third/handoff", ['version' => 1, 'mode' => 'softfile'])->assertNoContent();
        $this->login('designer', 'employee-one');
        $this->requestFrom('designer', 'POST', "$third/handoff/confirm", [])->assertNotFound();
        $this->requestFrom('owner', 'POST', "$third/handoff/confirm", [])->assertNoContent();
        $blockedDraft = $this->requestFrom('owner', 'POST', "$root/drafts", ['key' => (string) Str::uuid(), 'title' => 'Pending rating'])->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', "$root/drafts/$blockedDraft/submit", ['revision' => 1])->assertConflict()->assertJsonPath('message', 'Rate the completed Design task before submitting a new request.');
        $this->requestFrom('owner', 'POST', "$third/rating", ['stars' => 5])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$third/rating", ['stars' => 5])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$third/rating", ['stars' => 4])->assertConflict();
    }

    public function test_design_replacement_is_atomic_and_keeps_the_original_delivery_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        $calendar = [
            'holidays' => [],
            'categories' => ['demo' => ['quadrant' => 2, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]]],
        ];
        config(['app.development_design_calendar' => $calendar]);
        $root = '/api/portal/odcs/design';
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", [
            'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => 'demo',
            'title' => 'Original work', 'brief' => 'Original scope', 'mode' => 'auto',
        ])->assertCreated()->json('id');
        $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
        $task = "$root/requests/$id";
        $this->requestFrom('designer', 'POST', "$task/acc")->assertOk();
        $sla = $this->requestFrom('designer', 'POST', "$task/start")->assertOk()->json('sla_due_at');
        $this->requestFrom('designer', 'POST', "$task/outputs", ['key' => (string) Str::uuid(), 'output' => 'Original result'])->assertCreated();
        $this->requestFrom('spv', 'POST', "$task/review-spv", ['version' => 1, 'decision' => 'approve'])->assertOk();
        $this->requestFrom('owner', 'POST', "$task/review-orderer", [
            'version' => 1, 'decision' => 'revise', 'revision_kind' => 'major', 'reason' => 'Need another format',
        ])->assertOk()->assertJsonPath('status', 'replacement');
        $proposal = [
            'key' => (string) Str::uuid(), 'version' => 1, 'reason' => 'Additional deliverable',
            'title' => 'Replacement work', 'brief' => 'The new format', 'designer_id' => $designer,
            'category_code' => 'demo', 'mode' => 'auto',
        ];
        $this->requestFrom('owner', 'POST', "$task/replacements", $proposal)->assertForbidden();
        $this->requestFrom('designer', 'POST', "$task/replacements", ['version' => 2] + $proposal)->assertConflict();
        $first = $this->requestFrom('designer', 'POST', "$task/replacements", $proposal)->assertCreated()->json('id');
        $this->requestFrom('designer', 'POST', "$task/replacements", $proposal)->assertOk()->assertJsonPath('id', $first);
        $this->requestFrom('designer', 'POST', "$task/replacements", ['key' => (string) Str::uuid()] + $proposal)->assertConflict();
        $this->requestFrom('spv', 'GET', "$root/replacements?status=pending")->assertOk()
            ->assertJsonPath('data.0.trigger', 'major_scope')->assertJsonPath('data.0.orderer_reason', 'Need another format');
        $this->assertDatabaseCount('design_requests', 1);
        $this->requestFrom('admin', 'POST', "$task/replacements/$first/decision", ['decision' => 'approved'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$task/replacements/$first/decision", ['decision' => 'rejected'])->assertUnprocessable();
        $this->requestFrom('spv', 'POST', "$task/replacements/$first/decision", ['decision' => 'rejected', 'reason' => 'Clarify the scope'])->assertOk()
            ->assertJsonPath('status', 'rejected')->assertJsonPath('replacement_design_id', null);
        $this->requestFrom('owner', 'GET', $task)->assertOk()->assertJsonPath('status', 'replacement');

        $second = $this->requestFrom('designer', 'POST', "$task/replacements", ['key' => (string) Str::uuid()] + $proposal)->assertCreated()->json('id');
        $cancellation = $this->requestFrom('owner', 'POST', "$task/cancellations", ['key' => (string) Str::uuid()])->assertCreated()->json('id');
        $decision = ['decision' => 'approved'];
        config(['app.development_design_calendar.categories' => []]);
        $this->requestFrom('spv', 'POST', "$task/replacements/$second/decision", $decision)->assertUnprocessable();
        $this->assertDatabaseCount('design_request_drafts', 1);
        $this->assertDatabaseCount('design_requests', 1);
        $this->assertDatabaseHas('design_replacement_proposals', ['id' => $second, 'status' => 'pending']);
        config(['app.development_design_calendar' => $calendar]);
        $replacement = $this->requestFrom('spv', 'POST', "$task/replacements/$second/decision", $decision)->assertOk()->json('replacement_design_id');
        $this->assertNotNull($replacement);
        $this->requestFrom('spv', 'POST', "$task/replacements/$second/decision", $decision)->assertOk()->assertJsonPath('replacement_design_id', $replacement);
        $this->requestFrom('spv', 'POST', "$task/replacements/$second/decision", ['decision' => 'rejected', 'reason' => 'Changed'])->assertConflict();
        $this->requestFrom('owner', 'GET', "$root/requests/$replacement")->assertOk()->assertJsonPath('status', 'pending')
            ->assertJsonPath('replaces_design_id', $id)->assertJsonPath('conversation_id', null);
        $this->requestFrom('owner', 'GET', $task)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('replacement_design_id', $replacement);
        $this->requestFrom('owner', 'GET', "$task/timing")->assertOk()->assertJsonPath('first_delivered_version', 1)->assertJsonPath('sla_due_at', $sla);
        $this->requestFrom('owner', 'GET', "$task/history")->assertOk()->assertJsonPath('data.0.kind', 'replaced');
        $this->assertDatabaseHas('design_request_briefs', ['design_request_id' => $replacement, 'version' => 1, 'author_id' => $designer]);
        $this->assertDatabaseCount('design_requests', 2);
        $this->assertDatabaseCount('design_orderer_reviews', 1);
        $this->assertDatabaseHas('design_cancellations', ['id' => $cancellation, 'status' => 'superseded']);
        $rework = "$root/requests/$replacement";
        $this->requestFrom('owner', 'POST', "$task/rating", ['stars' => 5])->assertConflict();
        $this->requestFrom('designer', 'POST', "$rework/acc")->assertOk();
        $this->requestFrom('designer', 'POST', "$rework/start")->assertOk();
        $this->requestFrom('designer', 'POST', "$rework/outputs", ['key' => (string) Str::uuid(), 'output' => 'Replacement result'])->assertCreated();
        $this->requestFrom('spv', 'POST', "$rework/review-spv", ['version' => 1, 'decision' => 'approve'])->assertOk();
        $this->requestFrom('owner', 'POST', "$rework/review-orderer", ['version' => 1, 'decision' => 'approve'])->assertOk();
        $this->requestFrom('owner', 'POST', "$rework/handoff", ['version' => 1, 'mode' => 'print'])->assertUnprocessable();
        $this->requestFrom('owner', 'POST', "$rework/handoff", ['version' => 1, 'mode' => 'print', 'ga_reference' => 'GA-SYNTHETIC'])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$rework/handoff/confirm")->assertNotFound();
        $this->requestFrom('designer', 'POST', "$rework/handoff/confirm")->assertNoContent();
        $this->requestFrom('owner', 'POST', "$rework/rating", ['stars' => 5])->assertNoContent();
        $this->requestFrom('owner', 'GET', $task)->assertOk()->assertJsonPath('rating', 5);
        $this->requestFrom('owner', 'GET', $rework)->assertOk()->assertJsonPath('rating', 5);
    }

    public function test_design_manual_pauses_are_supervised_and_bound_to_the_active_work_session(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => [
            'holidays' => [],
            'categories' => ['demo' => ['quadrant' => 2, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]]],
        ]]);
        $root = '/api/portal/odcs/design';
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", [
            'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => 'demo',
            'title' => 'Timer test', 'brief' => 'Synthetic timer scope', 'mode' => 'auto',
        ])->assertCreated()->json('id');
        $design = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
        $task = "$root/requests/$design";
        $this->requestFrom('designer', 'POST', "$task/acc")->assertOk();
        $sla = $this->requestFrom('designer', 'POST', "$task/start")->assertOk()->json('sla_due_at');
        $session = $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->json('work_sessions.data.0.id');
        $payload = ['key' => (string) Str::uuid(), 'session_id' => $session, 'reason' => 'Request a temporary break'];
        $pause = $this->requestFrom('designer', 'POST', "$task/pause-requests", $payload)->assertCreated()->assertJsonPath('status', 'pending')->json('id');
        $this->requestFrom('designer', 'POST', "$task/pause-requests", $payload)->assertOk()->assertJsonPath('id', $pause);
        $this->requestFrom('spv', 'GET', "$root/pause-requests?status=pending")->assertOk()->assertJsonPath('data.0.id', $pause);
        $this->requestFrom('owner', 'GET', "$root/pause-requests")->assertForbidden();
        $this->requestFrom('designer', 'POST', "$task/pause-requests/$pause/decision", ['decision' => 'approved'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$task/pause-requests/$pause/decision", ['decision' => 'rejected'])->assertOk();
        $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->assertJsonPath('status', 'working')->assertJsonPath('work_sessions.data.0.ended_at', null);

        $pause = $this->requestFrom('designer', 'POST', "$task/pause-requests", ['key' => (string) Str::uuid()] + $payload)->assertCreated()->json('id');
        $this->travel(10)->minutes();
        $this->requestFrom('spv', 'POST', "$task/pause-requests/$pause/decision", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('sla_due_at', $sla)
            ->assertJsonPath('work_sessions.data.0.ended_at', '2026-12-04 01:10:00');
        $this->travel(5)->minutes();
        $this->requestFrom('designer', 'POST', "$task/start")->assertOk()->assertJsonPath('sla_due_at', $sla);
        $resumed = $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->assertJsonPath('work_sessions.data.0.started_at', '2026-12-04 01:15:00')
            ->json('work_sessions.data.0.id');
        $this->assertDatabaseHas('design_work_pauses', ['id' => $pause, 'resume_session_id' => $resumed]);
        $this->requestFrom('designer', 'POST', "$task/pause-requests", ['key' => (string) Str::uuid()] + $payload)->assertConflict();

        $pending = $this->requestFrom('designer', 'POST', "$task/pause-requests", ['key' => (string) Str::uuid(), 'session_id' => $resumed])
            ->assertCreated()->json('id');
        $direct = ['key' => (string) Str::uuid(), 'session_id' => $resumed];
        $this->requestFrom('admin', 'POST', "$task/pause", $direct)->assertForbidden();
        $this->requestFrom('spv', 'POST', "$task/pause", $direct)->assertCreated()->assertJsonPath('source', 'direct');
        $this->requestFrom('spv', 'POST', "$task/pause", $direct)->assertOk();
        $this->requestFrom('spv', 'POST', "$task/pause-requests/$pending/decision", ['decision' => 'approved'])->assertConflict();
        $this->assertDatabaseHas('design_work_pauses', ['id' => $pending, 'status' => 'superseded']);
        $this->requestFrom('designer', 'POST', "$task/start")->assertOk();

        $lastSession = $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->json('work_sessions.data.0.id');
        $pending = $this->requestFrom('designer', 'POST', "$task/pause-requests", ['key' => (string) Str::uuid(), 'session_id' => $lastSession])
            ->assertCreated()->json('id');
        $this->requestFrom('designer', 'POST', "$task/outputs", ['key' => (string) Str::uuid(), 'output' => 'Synthetic output'])->assertCreated();
        $this->requestFrom('spv', 'POST', "$task/pause-requests/$pending/decision", ['decision' => 'approved'])->assertConflict();
        $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->assertJsonPath('status', 'spv_review')->assertJsonPath('sla_due_at', $sla);
    }

    public function test_design_cancellations_release_capacity_only_when_effective(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => [
            'holidays' => [],
            'categories' => [
                'long' => ['quadrant' => 2, 'minutes' => 420, 'revisions' => 1, 'designers' => [$designer]],
                'short' => ['quadrant' => 2, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]],
            ],
        ]]);
        $root = '/api/portal/odcs/design';
        $draft = function (string $category) use ($root, $designer): int {
            return $this->requestFrom('owner', 'POST', "$root/drafts", [
                'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => $category,
                'title' => 'Cancellation test', 'brief' => 'Synthetic cancellation brief', 'mode' => 'auto',
            ])->assertCreated()->json('id');
        };
        $submit = function (int $draft) use ($root): string {
            $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');

            return "$root/requests/$id";
        };
        $pending = $submit($draft('long'));
        $probe = $draft('short');
        $this->requestFrom('owner', 'GET', "$root/drafts/$probe/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-05');
        $payload = ['key' => (string) Str::uuid(), 'reason' => 'No longer needed'];
        $this->requestFrom('designer', 'POST', "$pending/cancellations", $payload)->assertNotFound();
        $first = $this->requestFrom('owner', 'POST', "$pending/cancellations", $payload)->assertCreated()->assertJsonPath('status', 'approved')->json('id');
        $this->requestFrom('owner', 'POST', "$pending/cancellations", $payload)->assertOk()->assertJsonPath('id', $first);
        $this->requestFrom('designer', 'POST', "$pending/acc")->assertConflict();
        $this->requestFrom('owner', 'GET', "$root/drafts/$probe/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-04');

        $working = $submit($draft('long'));
        $design = (int) basename($working);
        $this->requestFrom('designer', 'POST', "$working/acc")->assertOk();
        $this->requestFrom('designer', 'POST', "$working/start")->assertOk();
        $request = $this->requestFrom('owner', 'POST', "$working/cancellations", $payload)->assertCreated()->assertJsonPath('status', 'pending')->json('id');
        $this->requestFrom('owner', 'GET', "$root/drafts/$probe/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-05');
        $this->requestFrom('spv', 'GET', "$root/cancellations?status=pending")->assertOk()->assertJsonPath('data.0.id', $request);
        $this->requestFrom('admin', 'POST', "$working/cancellations/$request/decision", ['decision' => 'approved'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$working/cancellations/$request/decision", ['decision' => 'rejected', 'reason' => 'Work still required'])->assertOk();
        $this->requestFrom('designer', 'GET', "$working/timing")->assertOk()->assertJsonPath('status', 'working')->assertJsonPath('work_sessions.data.0.ended_at', null);
        $request = $this->requestFrom('owner', 'POST', "$working/cancellations", ['key' => (string) Str::uuid()] + $payload)->assertCreated()->json('id');
        $this->travel(30)->minutes();
        $this->requestFrom('spv', 'POST', "$working/cancellations/$request/decision", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->requestFrom('spv', 'POST', "$working/cancellations/$request/decision", ['decision' => 'approved'])->assertOk();
        $this->requestFrom('designer', 'GET', "$working/timing")->assertOk()->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('work_sessions.data.0.ended_at', '2026-12-04 01:30:00')->assertJsonPath('work_sessions.data.0.end_reason', 'task_cancelled');
        $this->assertDatabaseHas('design_request_allocations', ['design_request_id' => $design, 'minutes' => 420]);
        $this->requestFrom('owner', 'GET', "$root/drafts/$probe/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-04');
        $this->requestFrom('owner', 'GET', "$working/history")->assertOk()->assertJsonPath('data.0.kind', 'cancelled');

        $queued = $submit($probe);
        $this->requestFrom('designer', 'POST', "$queued/acc")->assertOk();
        $request = $this->requestFrom('owner', 'POST', "$queued/cancellations", $payload)->assertCreated()->json('id');
        $direct = ['key' => (string) Str::uuid()];
        $this->requestFrom('spv', 'POST', "$queued/cancel", $direct)->assertCreated()->assertJsonPath('status', 'approved');
        $this->requestFrom('spv', 'POST', "$queued/cancel", $direct)->assertOk();
        $this->requestFrom('spv', 'POST', "$queued/cancellations/$request/decision", ['decision' => 'approved'])->assertConflict();
        $this->assertDatabaseHas('design_cancellations', ['id' => $request, 'status' => 'superseded']);
    }
}
