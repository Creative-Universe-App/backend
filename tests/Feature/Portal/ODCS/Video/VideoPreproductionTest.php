<?php

namespace Tests\Feature\Portal\ODCS\Video;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\InteractsWithDevelopmentPortal;

class VideoPreproductionTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_video_manager_assigns_scriptwriter_only_after_both_current_brief_approvals(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $writer = $this->submitCreative('writer', 'employee-two');
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $writer, 'creative_video_analyst')->assertOk();
        $root = '/api/portal/odcs/production/requests';
        $video = $this->requestFrom('owner', 'POST', $root, [
            'kind' => 'video', 'key' => (string) Str::uuid(), 'details' => [
                'title' => 'Synthetic video', 'purpose' => 'Training', 'duration_seconds' => 30,
                'concept' => 'Demonstration', 'distribution_channel' => 'Internal',
            ],
        ])->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', "$root/$video/submit", ['version' => 1])->assertOk();
        $assignment = ['version' => 1, 'user_id' => $writer, 'reason' => 'Initial assignment'];
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/scriptwriter", $assignment)->assertConflict();
        $this->requestFrom('owner', 'POST', "$root/$video/brief-acc", ['version' => 1])->assertOk();
        $this->requestFrom('manager', 'POST', "$root/$video/brief-acc", ['version' => 1])->assertOk();
        $this->requestFrom('admin', 'PUT', "$root/$video/assignments/scriptwriter", $assignment)->assertForbidden();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/scriptwriter", $assignment + [])->assertOk();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/editor", $assignment)->assertUnprocessable();
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$writer/transfer", ['department_code' => 'creative', 'role' => 'creative_video', 'reason' => 'Synthetic role change'])->assertNoContent();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/editor", $assignment)->assertOk();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/shooting", $assignment)->assertOk();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/shooting", $assignment)->assertOk();
        $this->assertSame(1, DB::table('video_assignment_events')->where('production_request_id', $video)->where('stage', 'shooting')->count());
        $this->requestFrom('manager', 'GET', "$root/$video/preproduction")->assertOk()->assertJsonPath('assignments.editor', $writer);
        $this->requestFrom('owner', 'GET', "$root/$video/preproduction")->assertOk()->assertJsonPath('approved_brief_version', 1);
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/scriptwriter", ['version' => 2, 'user_id' => $writer, 'reason' => 'Wrong version'])->assertConflict();
    }

    public function test_video_preproduction_material_is_written_only_by_assigned_scriptwriter_for_approved_version(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $writer = $this->submitCreative('writer', 'employee-two');
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $writer, 'creative_video_analyst')->assertOk();
        $root = '/api/portal/odcs/production/requests';
        $video = $this->requestFrom('owner', 'POST', $root, ['kind' => 'video', 'key' => (string) Str::uuid(), 'details' => [
            'title' => 'Synthetic video', 'purpose' => 'Training', 'duration_seconds' => 30, 'concept' => 'Demo', 'distribution_channel' => 'Internal',
        ]])->assertCreated()->json('id');
        foreach (['submit', 'brief-acc'] as $action) {
            $this->requestFrom('owner', 'POST', "$root/$video/$action", ['version' => 1])->assertOk();
        }
        $this->requestFrom('manager', 'POST', "$root/$video/brief-acc", ['version' => 1])->assertOk();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/scriptwriter", ['version' => 1, 'user_id' => $writer, 'reason' => 'Initial'])->assertOk();
        $material = ['version' => 1, 'storyline' => 'Story', 'dialogue' => 'Hello', 'tone' => 'Clear', 'message' => 'Message', 'target_script' => '2026-12-08', 'target_editing' => '2026-12-09', 'target_final' => '2026-12-10'];
        $this->requestFrom('owner', 'PUT', "$root/$video/preproduction", $material)->assertForbidden();
        $this->requestFrom('writer', 'PUT', "$root/$video/preproduction", array_replace($material, ['version' => 2]))->assertConflict();
        $this->requestFrom('writer', 'PUT', "$root/$video/preproduction", $material)->assertOk();
        $this->requestFrom('writer', 'GET', "$root/$video/preproduction")->assertOk()->assertJsonPath('material.storyline', 'Story');
        $priority = ['version' => 1, 'priority' => 2, 'reason' => 'Synthetic workload adjustment'];
        $this->requestFrom('writer', 'PUT', "$root/$video/preproduction/priority", $priority)->assertForbidden();
        $this->requestFrom('manager', 'PUT', "$root/$video/preproduction/priority", array_replace($priority, ['version' => 2]))->assertConflict();
        $this->requestFrom('manager', 'PUT', "$root/$video/preproduction/priority", $priority)->assertOk()->assertJsonPath('priority', 2);
        $this->requestFrom('writer', 'GET', "$root/$video/preproduction")->assertOk()->assertJsonPath('priority', 2);
    }
}
