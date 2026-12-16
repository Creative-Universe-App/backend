<?php

namespace Tests\Feature\Fixtures\CreativeSpace;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssessmentTest extends TestCase
{
    use RefreshDatabase;

    private function actor(?string $grant = null, bool $creative = true): int
    {
        $department = DB::table('departments')->where('code', 'creative')->value('id')
            ?? DB::table('departments')->insertGetId(['code' => 'creative', 'name' => 'Creative']);
        $id = DB::table('users')->insertGetId(['name' => 'Synthetic', 'department_id' => $creative ? $department : null]);
        DB::table('auth_identities')->insert(['user_id' => $id, 'provider' => 'doran', 'provider_subject' => "assess-$id", 'username' => "assess-$id"]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => $creative ? 'creative_designer' : 'member', 'access_enabled' => true]);
        DB::table('onboarding_states')->insert(['user_id' => $id, 'status' => 'completed', 'session_generation' => 1, 'submitted_at' => now()]);
        if ($creative) {
            DB::table('creative_memberships')->insert(['user_id' => $id, 'role' => 'creative_designer', 'started_at' => '2025-01-15 00:00:00']);
        }
        if ($grant !== null) {
            DB::table('fixture_assessment_grants')->insert(['user_id' => $id, 'scope' => $grant]);
        }

        return $id;
    }

    private function asActor(int $id): static
    {
        return $this->withSession(['doran_fixture_candidate_id' => $id, 'doran_fixture_generation' => 1]);
    }

    public function test_only_explicit_fixture_manager_can_publish_even_with_a_valid_session(): void
    {
        config(['app.local_portal_fixture' => true]);
        $member = $this->actor();
        $peer = $this->actor();
        $url = "/api/creative-space/assessments/$member/2025-01/publish";
        $this->postJson($url, ['revision' => 0])->assertUnauthorized();
        $this->asActor($peer)->postJson($url, ['revision' => 0])->assertForbidden();
        $this->asActor($this->actor('manager'))->postJson($url, ['revision' => 0])->assertConflict();
        config(['app.local_portal_fixture' => false]);
        $this->postJson($url, ['revision' => 0])->assertNotFound();
    }

    public function test_parts_are_versioned_and_publication_freezes_evidence_and_access(): void
    {
        config(['app.local_portal_fixture' => true]);
        $member = $this->actor();
        $peer = $this->actor();
        $manager = $this->actor('manager');
        $spv = $this->actor('spv');
        $hrd = $this->actor('hrd', false);
        $task = DB::table('fixture_design_requests')->insertGetId([
            'requester_id' => $peer, 'designer_id' => $member, 'submit_key' => 'synthetic', 'payload_hash' => 'synthetic',
            'category' => 'synthetic', 'title' => 'synthetic', 'brief' => 'PRIVATE BRIEF', 'mode' => 'normal',
            'target_date' => '2025-01-20', 'minutes' => 30, 'quadrant' => 1, 'status' => 'delivered',
            'submitted_at' => '2025-01-16', 'first_delivered_at' => '2025-01-20 12:00:00', 'sla_due_at' => '2025-01-20 10:00:00',
        ]);
        $draft = "/api/creative-space/assessments/$member/2025-01";
        $report = "/api/creative-space/reports/$member/2025-01";
        $scores = ['collaborative' => 0, 'performance' => 30];
        $this->asActor($member)->getJson($report)->assertNotFound();
        $this->asActor($spv)->putJson($draft, ['revision' => 0, 'scores' => ['hrd' => 10]])->assertForbidden();
        $this->putJson($draft, ['revision' => 0, 'scores' => ['performance' => 51]])->assertUnprocessable();
        $this->putJson($draft, ['revision' => 0, 'scores' => $scores])->assertOk()->assertJsonPath('revision', 1);
        $this->asActor($manager)->postJson("$draft/publish", ['revision' => 1])->assertConflict();
        $this->asActor($hrd)->putJson($draft, ['revision' => 0, 'scores' => ['hrd' => 10]])->assertConflict();
        $this->putJson($draft, ['revision' => 1, 'scores' => ['hrd' => 10]])->assertOk();
        $publication = ['revision' => 2, 'design_task_id' => $task, 'evidence_reason' => 'Synthetic review'];
        $this->asActor($manager)->postJson("$draft/publish", array_replace($publication, ['design_task_id' => $task + 1]))->assertUnprocessable();
        $this->asActor($manager)->postJson("$draft/publish", $publication)->assertOk()->assertJsonPath('total', 40);
        $this->postJson("$draft/publish", $publication)->assertOk();
        $this->assertDatabaseCount('fixture_assessment_reports', 1);
        DB::table('fixture_design_requests')->where('id', $task)->update(['first_delivered_at' => '2025-01-20 09:00:00']);
        $this->asActor($peer)->getJson($report)->assertOk()->assertExactJson(['total' => 40]);
        $this->getJson("$report/detail")->assertForbidden();
        $this->getJson("$report/pdf")->assertForbidden();
        $this->asActor($hrd)->getJson("$report/detail")->assertForbidden();
        $this->asActor($spv)->getJson("$report/detail")->assertOk()->assertJsonMissingPath('scores.hrd')->assertJsonMissingPath('total');
        $this->asActor($member)->getJson("$report/detail")->assertOk()->assertJsonPath('scores.collaborative', 0)
            ->assertJsonPath('ranges.0.start', '2025-01-15 00:00:00')->assertJsonPath('evidence.design.first_delivered_at', '2025-01-20 12:00:00')
            ->assertDontSee('PRIVATE BRIEF');
        $pdf = $this->get("$report/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $pdf->getContent());
        $this->assertStringContainsString('2025-01-20 12:00:00', $pdf->getContent());
        $this->asActor($manager)->postJson("$draft/correct", ['revision' => 2, 'reason' => 'Synthetic correction'])->assertOk();
        $this->putJson($draft, ['revision' => 3, 'scores' => ['performance' => 31]])->assertOk();
        $this->asActor($member)->getJson($report)->assertOk()->assertJsonPath('total', 40);
        $this->asActor($manager)->postJson("$draft/publish", ['revision' => 4])->assertOk()->assertJsonPath('total', 41);
        $this->assertDatabaseCount('fixture_assessment_reports', 2);
        DB::table('creative_memberships')->where('user_id', $member)->update(['ended_at' => now()]);
        $this->asActor($member)->getJson("$report/pdf")->assertForbidden();
        $this->asActor($peer)->getJson($report)->assertForbidden();
        $this->asActor($manager)->getJson("$report/detail")->assertOk()->assertJsonPath('total', 41);
    }
}
