<?php

namespace Tests\Feature\Portal\ODCS\Production;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithDevelopmentPortal;
use Tests\TestCase;

class ProductionIntakeTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_intake_checks_role_payload_and_task_in_endpoint_order(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $crew = $this->submitCreative('crew', 'employee-two');
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $crew, 'creative_video')->assertOk();

        $root = '/api/portal/odcs/production/requests';
        $video = ['key' => (string) Str::uuid(), 'kind' => 'video', 'details' => ['title' => 'Internal video']];
        $this->requestFrom('crew', 'POST', $root, [])->assertForbidden();
        $this->requestFrom('manager', 'POST', $root, ['kind' => 'video'])->assertUnprocessable()->assertJsonValidationErrors('key');
        $this->requestFrom('manager', 'POST', $root, array_replace($video, ['details' => ['duration_seconds' => 0]]))->assertForbidden();
        $this->requestFrom('owner', 'POST', $root, array_replace($video, ['details' => ['duration_seconds' => 0]]))
            ->assertUnprocessable()->assertJsonValidationErrors('details.duration_seconds');

        $draft = $this->requestFrom('owner', 'POST', $root, $video)->assertCreated()->json('id');
        $this->requestFrom('manager', 'PUT', "$root/$draft/brief", [])->assertNotFound();
        $this->requestFrom('manager', 'POST', "$root/$draft/submit", [])->assertNotFound();
        $this->requestFrom('manager', 'POST', "$root/$draft/brief-acc", [])->assertNotFound();
        $this->requestFrom('owner', 'POST', "$root/$draft/brief-acc", [])->assertUnprocessable()->assertJsonValidationErrors('version');
    }

    public function test_internal_video_and_photo_intake_preserve_briefs_and_versioned_video_acc(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00 Asia/Jakarta'));
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $crew = $this->submitCreative('crew', 'employee-two');
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $crew, 'creative_video')->assertOk();
        $root = '/api/portal/odcs/production/requests';
        $initial = ['kind' => 'video', 'key' => (string) Str::uuid(), 'details' => ['title' => 'Internal video']];
        $this->requestFrom('crew', 'POST', $root, $initial)->assertForbidden();
        $this->requestFrom('manager', 'POST', $root, $initial)->assertForbidden();
        $video = $this->requestFrom('owner', 'POST', $root, $initial)->assertCreated()->assertJsonPath('status', 'draft')->json('id');
        $this->requestFrom('owner', 'POST', $root, $initial)->assertOk()->assertJsonPath('id', $video);
        $this->requestFrom('manager', 'GET', "$root/$video")->assertNotFound();
        $this->requestFrom('owner', 'POST', "$root/$video/submit", ['version' => 1])->assertUnprocessable();
        $this->requestFrom('owner', 'POST', "$root/$video/brief-acc", ['version' => 1])->assertConflict();
        $details = [
            'title' => 'Internal video', 'purpose' => 'Internal training', 'duration_seconds' => 90, 'concept' => 'Demonstration',
            'distribution_channel' => 'Internal learning portal', 'reference_links' => ['https://example.test/reference'],
        ];
        $this->requestFrom('owner', 'PUT', "$root/$video/brief", ['version' => 1, 'details' => $details + ['account' => 'unknown']])->assertUnprocessable();
        $this->requestFrom('owner', 'PUT', "$root/$video/brief", ['version' => 1, 'details' => $details])->assertOk()->assertJsonPath('brief_version', 2);
        $this->requestFrom('owner', 'POST', "$root/$video/submit", ['version' => 1])->assertConflict();
        $this->requestFrom('owner', 'POST', "$root/$video/submit", ['version' => 2])->assertOk()->assertJsonPath('status', 'brief_review');
        $this->requestFrom('manager', 'GET', "$root?kind=video")->assertOk()->assertJsonPath('data.0.title', 'Internal video');
        $this->requestFrom('crew', 'GET', "$root/$video")->assertNotFound();
        $this->requestFrom('admin', 'POST', "$root/$video/brief-acc", ['version' => 2])->assertForbidden();
        $this->requestFrom('manager', 'POST', "$root/$video/brief-acc", ['version' => 2])->assertOk()->assertJsonPath('approved_brief_version', null);
        $updated = ['concept' => 'Demonstration for new staff'] + $details;
        $this->requestFrom('owner', 'PUT', "$root/$video/brief", ['version' => 2, 'details' => $updated])->assertOk()->assertJsonPath('brief_version', 3);
        $this->requestFrom('owner', 'POST', "$root/$video/brief-acc", ['version' => 2])->assertConflict();
        $this->requestFrom('owner', 'POST', "$root/$video/brief-acc", ['version' => 3])->assertOk()->assertJsonPath('status', 'brief_review');
        $this->requestFrom('manager', 'POST', "$root/$video/brief-acc", ['version' => 3])->assertOk()
            ->assertJsonPath('status', 'preproduction')->assertJsonPath('approved_brief_version', 3);
        $this->requestFrom('manager', 'POST', "$root/$video/brief-acc", ['version' => 3])->assertOk();
        $this->requestFrom('owner', 'PUT', "$root/$video/brief", ['version' => 3, 'details' => $details])->assertConflict();
        $this->requestFrom('owner', 'GET', "$root/$video/briefs")->assertOk()->assertJsonPath('data.0.details.concept', 'Demonstration for new staff')
            ->assertJsonCount(2, 'data.0.approvals')->assertJsonCount(1, 'data.1.approvals')->assertJsonPath('data.1.details.concept', 'Demonstration');
        $this->assertDatabaseCount('production_brief_approvals', 3);

        $photo = $this->requestFrom('owner', 'POST', $root, [
            'key' => (string) Str::uuid(), 'kind' => 'photo',
            'details' => ['title' => 'Product photo', 'photo_kind' => 'product', 'subject' => 'Synthetic camera'],
        ])->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', "$root/$photo/submit", ['version' => 1])->assertOk()->assertJsonPath('status', 'photo_pending');
        $this->requestFrom('manager', 'GET', "$root?kind=photo")->assertOk()->assertJsonPath('data.0.id', $photo);
        $this->requestFrom('manager', 'POST', "$root/$photo/brief-acc", ['version' => 1])->assertNotFound();
        $this->requestFrom('crew', 'GET', "$root/$photo")->assertNotFound();
        $url = "$root/$photo/moodboards";
        $board = ['key' => (string) Str::uuid(), 'notes' => 'Synthetic lighting reference'];
        $this->requestFrom('crew', 'POST', $url, $board)->assertForbidden();
        $this->requestFrom('manager', 'PUT', "$url/assignment", ['user_id' => $crew])->assertNoContent();
        $this->requestFrom('crew', 'POST', $url, $board)->assertCreated()->assertJsonPath('version', 1);
        $this->requestFrom('crew', 'POST', $url, $board)->assertOk()->assertJsonPath('version', 1);
        $this->requestFrom('owner', 'GET', $url)->assertOk()->assertJsonPath('data.0.notes', $board['notes']);
        $this->requestFrom('manager', 'POST', "$url/1/decision", ['decision' => 'approved'])->assertNotFound();
        $this->requestFrom('owner', 'POST', "$url/1/decision", ['decision' => 'changes_requested', 'feedback' => 'Synthetic changes'])->assertOk();
        $second = ['key' => (string) Str::uuid(), 'notes' => 'Synthetic updated moodboard'];
        $this->requestFrom('crew', 'POST', $url, $second)->assertCreated()->assertJsonPath('version', 2);
        $this->requestFrom('owner', 'POST', "$url/1/decision", ['decision' => 'approved'])->assertConflict();
        $this->requestFrom('owner', 'POST', "$url/2/decision", ['decision' => 'approved'])->assertOk()->assertJsonPath('decision', 'approved');
        $this->requestFrom('owner', 'GET', $url)->assertOk()->assertJsonPath('data.1.feedback', 'Synthetic changes');
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/shooting", ['version' => 3, 'user_id' => $crew, 'reason' => 'Shared session'])->assertOk();
        $calendar = '/api/portal/odcs/production/agendas';
        $slot = ['tasks' => [$photo, $video], 'pic' => $crew, 'date' => '2026-12-15', 'starts_at' => '09:00', 'ends_at' => '10:00', 'location' => 'Studio A'];
        $this->requestFrom('owner', 'POST', $calendar, $slot)->assertForbidden();
        $agenda = $this->requestFrom('manager', 'POST', $calendar, $slot)->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', $calendar, $slot)->assertConflict();
        $another = DB::table('production_requests')->insertGetId(array_replace((array) DB::table('production_requests')->find($photo), [
            'id' => null, 'create_key' => (string) Str::uuid(),
        ]));
        DB::table('production_photo_moodboards')->insert(array_replace((array) DB::table('production_photo_moodboards')->where('production_request_id', $photo)->latest('version')->first(), [
            'id' => null, 'production_request_id' => $another,
        ]));
        $otherSlot = array_replace($slot, ['tasks' => [$another], 'starts_at' => '09:30', 'ends_at' => '10:30', 'location' => 'Studio C']);
        $this->requestFrom('manager', 'POST', $calendar, $otherSlot)->assertConflict()->assertJsonPath('message', 'A scheduled session already uses this PIC, location, or talent.');
        $this->requestFrom('owner', 'GET', "$calendar/$agenda")->assertOk()->assertJsonPath('location', 'Studio A');
        $this->requestFrom('crew', 'GET', "$calendar/$agenda")->assertOk()->assertJsonPath('tasks', [$video, $photo]);
        $update = ['date' => '2026-12-16', 'starts_at' => '09:00', 'ends_at' => '10:00', 'location' => 'Studio B', 'revision' => 1, 'reason' => 'Synthetic move'];
        $this->requestFrom('manager', 'PATCH', "$calendar/$agenda", $update)->assertOk()->assertJsonPath('revision', 2);
        $this->requestFrom('manager', 'PATCH', "$calendar/$agenda", $update)->assertConflict();
        $this->requestFrom('manager', 'POST', "$calendar/$agenda/cancel", ['revision' => 2, 'reason' => 'Synthetic cancellation'])->assertNoContent();
        $this->requestFrom('manager', 'POST', $calendar, $otherSlot)->assertCreated();
        $this->requestFrom('crew', 'GET', "$calendar/$agenda")->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('history.0.reason', 'Synthetic move');
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/editor", ['version' => 3, 'user_id' => $crew, 'reason' => 'Synthetic edit'])->assertOk();
        $outputs = "$root/$video/outputs";
        $data = ['key' => (string) Str::uuid(), 'reference' => 'https://example.test/private/v1', 'working_reference' => 'https://example.test/private/project'];
        $this->requestFrom('owner', 'POST', $outputs, $data)->assertForbidden();
        $output = $this->requestFrom('crew', 'POST', $outputs, $data)->assertCreated()->json('id');
        $this->requestFrom('crew', 'POST', $outputs, $data)->assertOk()->assertJsonPath('id', $output);
        $this->requestFrom('owner', 'GET', $outputs)->assertOk()->assertJsonCount(0, 'data');
        $this->requestFrom('owner', 'POST', "$outputs/$output/accept", [])->assertConflict();
        $this->requestFrom('manager', 'POST', "$outputs/$output/review", ['decision' => 'approved'])->assertNoContent();
        $this->requestFrom('owner', 'GET', $outputs)->assertOk()->assertJsonPath('data.0.reference', $data['reference'])->assertJsonMissingPath('data.0.working_reference');
        $publication = ['reference' => 'https://example.test/public/result'];
        $this->requestFrom('owner', 'POST', "$outputs/$output/publication", $publication)->assertConflict();
        $this->requestFrom('owner', 'POST', "$outputs/$output/revise", ['feedback' => 'Synthetic cut'])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$outputs/$output/accept", [])->assertConflict();
        $final = $this->requestFrom('crew', 'POST', $outputs, ['key' => (string) Str::uuid(), 'reference' => 'https://example.test/private/v2'])->assertCreated()->assertJsonPath('version', 2)->json('id');
        $this->requestFrom('manager', 'POST', "$outputs/$output/review", ['decision' => 'approved'])->assertConflict();
        $this->requestFrom('manager', 'POST', "$outputs/$final/review", ['decision' => 'approved'])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$outputs/$final/accept", [])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$outputs/$final/accept", [])->assertNoContent();
        $this->assertDatabaseCount('production_publication_records', 0);
        $this->requestFrom('owner', 'POST', "$outputs/$final/publication", $publication)->assertNoContent();
        $this->assertDatabaseHas('production_publication_records', ['output_id' => $final, 'reference' => $publication['reference']]);
        $this->assertDatabaseHas('production_requests', ['id' => $video, 'status' => 'completed']);
        $photoOutput = $this->requestFrom('crew', 'POST', "$root/$photo/outputs", ['key' => (string) Str::uuid(), 'reference' => 'https://example.test/private/photos'])->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', "$root/$photo/outputs/$photoOutput/review", ['decision' => 'approved'])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$root/$photo/outputs/$photoOutput/accept", [])->assertNoContent();
        $this->assertDatabaseHas('production_requests', ['id' => $photo, 'status' => 'completed']);
        config(['app.development_creative_assessment_rubrics.2026-12' => ['version' => 'synthetic-v1', 'maximum' => ['collaborative' => 10, 'performance' => 10, 'hrd' => 10]]]);
        $assessment = "/api/portal/creative-space/assessments/$crew/2026-12";
        $this->requestFrom('manager', 'PUT', $assessment, ['revision' => 0, 'scores' => ['collaborative' => 6, 'performance' => 7]])->assertOk();
        $this->requestFrom('admin', 'PUT', $assessment, ['revision' => 1, 'scores' => ['hrd' => 9], 'attendance' => ['reference' => 'Synthetic', 'present_days' => 1]])->assertOk();
        $publish = ['revision' => 2, 'production_task_ids' => [$video, $photo], 'production_evidence_reason' => 'Synthetic work review'];
        $this->requestFrom('manager', 'POST', "$assessment/publish", ['production_task_ids' => [$video + 1000]] + $publish)->assertUnprocessable();
        $this->requestFrom('manager', 'POST', "$assessment/publish", $publish)->assertOk()->assertJsonPath('total', 22);
        $report = "/api/portal/creative-space/reports/$crew/2026-12";
        $this->requestFrom('manager', 'GET', $report)->assertOk()->assertJsonPath('evidence.production.0.task_id', $video)
            ->assertJsonPath('evidence.production.0.stages', ['editor', 'shooting'])->assertJsonPath('evidence.production.0.output_version', 2)
            ->assertJsonPath('evidence.production.1.task_id', $photo)->assertJsonPath('evidence.production.1.moodboard_version', 2)
            ->assertJsonMissingPath('evidence.production.0.reference');
        $this->requestFrom('manager', 'POST', "$assessment/publish", $publish)->assertOk();
        $this->requestFrom('manager', 'POST', "$assessment/publish", ['production_task_ids' => [$photo]] + $publish)->assertConflict();
        $this->requestFrom('crew', 'GET', $report)->assertOk()->assertJsonMissingPath('evidence.production');
        DB::table('production_publication_records')->where('output_id', $final)->update(['recorded_at' => '2026-12-08 10:00:00']);
        $this->requestFrom('manager', 'GET', $report)->assertOk()->assertJsonPath('evidence.production.0.publication_recorded_at', '2026-12-07 01:00:00');
        $this->assertStringContainsString('Production video task', $this->requestFrom('manager', 'GET', "$report/pdf")->assertOk()->getContent());
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$crew/resign")->assertNoContent();
        $handoff = DB::table('notifications')->where('type', 'production_assignment_review_required')->sole();
        $this->assertSame((string) $another, $handoff->target);
        $this->assertDatabaseHas('notification_recipients', ['notification_id' => $handoff->id, 'user_id' => $manager]);
        $this->requestFrom('manager', 'POST', "/api/portal/notifications/$handoff->id/open")->assertOk()->assertJsonPath('destination', "$root/$another");
        $this->requestFrom('crew', 'GET', "$root/$another/moodboards")->assertUnauthorized();
        $this->assertDatabaseHas('production_requests', ['id' => $another, 'moodboard_assignee_id' => $crew]);
        $this->assertDatabaseCount('fixture_video_tasks', 0);
        $this->assertDatabaseCount('fixture_photo_tasks', 0);
    }
}
