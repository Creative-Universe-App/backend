<?php

namespace Tests\Feature\Fixtures\Retail;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RetailTest extends TestCase
{
    use RefreshDatabase;

    public function test_kv_creation_requires_vendor_and_reuses_an_exact_branch_on_distinct_submissions(): void
    {
        $manager = $this->account('member');
        $designer = $this->account('creative_designer');
        config(['app.local_portal_fixture' => true, 'app.retail_fixture.manager' => $manager]);
        $url = '/api/retail/tasks';
        $data = ['reference' => 'one', 'branch' => ['name' => 'Synthetic Shop', 'location' => 'Synthetic Mall'], 'assignees' => [$designer], 'deadline' => '2027-01-15'];
        $this->asAccount($designer)->postJson($url, $data)->assertForbidden();
        $this->asAccount($manager)->postJson($url, $data)->assertUnprocessable();
        $data['vendor'] = 'fushion';
        $data['support'] = ['synthetic brief'];
        $one = $this->postJson($url, $data)->assertCreated()->json();
        $this->getJson($url.'/'.$one['id'])->assertOk()->assertJsonPath('files.0.kind', 'support');
        $this->postJson($url, $data)->assertOk()->assertJsonPath('id', $one['id']);
        $data['reference'] = 'two';
        $data['branch']['name'] = 'synthetic   shop';
        $this->postJson($url, $data)->assertCreated()->assertJsonPath('store_id', $one['store_id']);
        $this->assertDatabaseCount('fixture_retail_stores', 1);
        $this->assertDatabaseCount('fixture_retail_tasks', 2);
    }

    public function test_cc_is_read_only_and_revocation_also_denies_file_access(): void
    {
        $manager = $this->account('member');
        $cc = $this->account('member');
        $designer = $this->account('creative_designer');
        config(['app.local_portal_fixture' => true, 'app.retail_fixture.manager' => $manager]);
        $url = '/api/retail/tasks';
        $id = $this->asAccount($manager)->postJson($url, [
            'reference' => 'cc', 'branch' => ['name' => 'Synthetic', 'location' => 'Synthetic'],
            'vendor' => 'mireco', 'assignees' => [$designer], 'cc' => [$cc], 'deadline' => '2027-01-15',
        ])->assertCreated()->json('id');
        $url .= "/$id";
        $this->asAccount($cc)->getJson($url)->assertOk()->assertJsonPath('vendor', 'mireco');
        $this->postJson("$url/files", ['kind' => 'draft', 'content' => 'sample'])->assertForbidden();
        $this->patchJson("$url/people", ['cc' => []])->assertForbidden();
        $file = $this->asAccount($designer)->postJson("$url/files", ['kind' => 'draft', 'content' => 'sample'])->assertCreated()->json('id');
        $this->asAccount($cc)->getJson("$url/files/$file")->assertOk()->assertJsonPath('content', 'sample');
        $this->asAccount($manager)->patchJson("$url/people", ['cc' => []])->assertNoContent();
        $this->asAccount($cc)->getJson($url)->assertForbidden();
        $this->getJson("$url/files/$file")->assertForbidden();
    }

    public function test_leader_records_current_external_approval_and_actual_email_time(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 14)->setTime(10, 0));
        $manager = $this->account('member');
        $leader = $this->account('member');
        $designer = $this->account('creative_designer');
        config(['app.local_portal_fixture' => true, 'app.retail_fixture' => ['manager' => $manager]]);
        $url = '/api/retail/tasks';
        $id = $this->asAccount($manager)->postJson($url, [
            'reference' => 'workflow', 'branch' => ['name' => 'Synthetic', 'location' => 'Synthetic'],
            'vendor' => 'mireco', 'assignees' => [$designer], 'deadline' => '2027-01-15',
        ])->assertCreated()->json('id');
        $url .= "/$id";
        $this->asAccount($leader)->postJson("$url/status", ['status' => 'draft_approved'])->assertForbidden();
        config(['app.retail_fixture.leader' => $leader]);
        $draft = $this->asAccount($designer)->postJson("$url/files", ['kind' => 'draft', 'content' => 'draft'])->assertCreated()->json('id');
        $review = ['occurred_at' => '2027-01-14 10:00:00', 'file_id' => $draft];
        $this->asAccount($leader)->postJson("$url/status", $review + ['status' => 'draft_approved'])->assertOk();
        $this->postJson("$url/status", ['status' => 'designing'])->assertOk();
        $old = $this->asAccount($designer)->postJson("$url/files", ['kind' => 'design', 'content' => 'old'])->assertCreated()->json('id');
        $new = $this->postJson("$url/files", ['kind' => 'design', 'content' => 'new'])->assertCreated()->json('id');
        $review['file_id'] = $old;
        $this->asAccount($leader)->postJson("$url/status", $review + ['status' => 'design_approved'])->assertConflict();
        $review['file_id'] = $new;
        $this->postJson("$url/status", $review + ['status' => 'design_approved'])->assertOk();
        $latest = $this->asAccount($designer)->postJson("$url/files", ['kind' => 'design', 'content' => 'replacement'])->assertCreated()->json('id');
        $this->asAccount($leader)->postJson("$url/status", ['status' => 'sent', 'file_id' => $latest, 'occurred_at' => '2027-01-14 10:00:00'])->assertConflict();
        $this->postJson("$url/status", ['status' => 'design_approved', 'file_id' => $latest, 'occurred_at' => '2027-01-14 10:00:00'])->assertOk();
        $this->travel(2)->days();
        $this->postJson("$url/status", ['status' => 'sent', 'file_id' => $latest, 'occurred_at' => '2027-01-15 19:00:00'])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('sent_at', '2027-01-15 19:00:00')
            ->assertJsonPath('history.9.actor', $leader)->assertJsonPath('history.9.recorded_at', '2027-01-16 10:00:00');
        $this->asAccount($manager)->getJson('/api/retail/performance?from=2027-01-01&to=2027-01-31')->assertOk()
            ->assertJsonPath('on_time', 1)->assertJsonPath('sent_late', 0)->assertJsonPath('average_completion_seconds', 118800);
    }

    public function test_opening_reschedule_preserves_kv_deadline_and_reports_exclude_cancelled(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 16)->setTime(10, 0));
        $manager = $this->account('member');
        $leader = $this->account('member');
        $cc = $this->account('member');
        $designer = $this->account('creative_designer');
        config(['app.local_portal_fixture' => true, 'app.retail_fixture' => ['manager' => $manager, 'leader' => $leader]]);
        $base = '/api/retail';
        $payload = ['reference' => 'branding', 'branch' => ['name' => 'Synthetic', 'location' => 'Mall'], 'vendor' => 'fushion', 'assignees' => [$designer], 'cc' => [$cc], 'deadline' => '2027-01-14'];
        $task = $this->asAccount($manager)->postJson("$base/tasks", $payload)->assertCreated()->json();
        $other = $this->postJson("$base/tasks", array_replace($payload, ['reference' => 'other']))->assertCreated()->json('id');
        $store = $task['store_id'];
        $opening = $this->postJson("$base/stores/$store/openings", ['scheduled' => '2027-01-20'])->assertCreated()->json('id');
        $this->patchJson("$base/openings/$opening", ['revision' => 1, 'scheduled' => '2027-02-01', 'note' => 'Synthetic delay'])->assertOk();
        $this->patchJson("$base/openings/$opening", ['revision' => 1, 'scheduled' => '2027-03-01', 'note' => 'Stale'])->assertConflict();
        $this->getJson("$base/timeline?year=2027")->assertOk()->assertJsonPath('months.0.total', 0)->assertJsonPath('months.1.total', 1);
        $this->getJson("$base/tasks/{$task['id']}")->assertOk()->assertJsonPath('deadline', '2027-01-14');
        $this->asAccount($leader)->patchJson("$base/tasks/{$task['id']}/deadline", ['deadline' => '2027-01-16', 'note' => 'Separate KV decision'])->assertOk();
        $this->postJson("$base/tasks/$other/status", ['status' => 'cancelled', 'note' => 'Synthetic cancellation'])->assertOk();
        $report = "$base/performance?from=2027-01-01&to=2027-01-31";
        $this->asAccount($cc)->getJson($report)->assertForbidden();
        $this->asAccount($manager)->getJson($report)->assertOk()->assertJsonPath('cancelled', 1)->assertJsonPath('open_overdue', 0);
        $this->putJson("$base/access/report/$cc", ['allowed' => true])->assertNoContent();
        $this->asAccount($cc)->getJson($report)->assertOk();
        $this->getJson("$base/timeline?year=2027")->assertForbidden();
    }

    public function test_branding_grant_exposes_progress_but_not_unrelated_kv_history(): void
    {
        $manager = $this->account('member');
        $viewer = $this->account('member');
        $designer = $this->account('creative_designer');
        config(['app.local_portal_fixture' => true, 'app.retail_fixture.manager' => $manager]);
        $base = '/api/retail';
        $store = $this->asAccount($manager)->postJson("$base/stores", ['name' => 'Fixture One', 'location' => 'Fixture Mall'])->assertCreated()->json('id');
        $task = $this->postJson("$base/tasks", ['reference' => 'invisible', 'store_id' => $store, 'vendor' => 'fushion', 'assignees' => [$designer], 'deadline' => '2027-01-15'])->assertCreated()->json('id');
        $this->patchJson("$base/stores/$store", ['name' => 'Fixture Renamed', 'location' => 'Fixture Mall', 'note' => 'Correction'])->assertOk();
        $this->getJson("$base/tasks/$task")->assertOk()->assertJsonPath('store_id', $store);
        $opening = $this->postJson("$base/stores/$store/openings", [])->assertCreated()->json('id');
        $changes = ['revision' => 1, 'note' => 'Synthetic progress', 'stages' => [
            ['code' => 'branding', 'required' => true, 'status' => 'complete'],
            ['code' => 'installation', 'required' => true, 'status' => 'active'],
            ['code' => 'publication', 'required' => true, 'status' => 'not_applicable', 'note' => 'Not applicable'],
        ]];
        $this->patchJson("$base/openings/$opening", $changes + ['status' => 'complete'])->assertConflict();
        $this->patchJson("$base/openings/$opening", $changes)->assertOk()->assertJsonPath('progress', 50);
        $this->putJson("$base/access/branding/$viewer", ['allowed' => true])->assertNoContent();
        $this->asAccount($viewer)->getJson("$base/stores/$store")->assertOk()->assertJsonPath('store.name', 'Fixture Renamed')->assertJsonPath('tasks', []);
        $this->asAccount($manager)->putJson("$base/access/branding/$viewer", ['allowed' => false])->assertNoContent();
        $this->asAccount($viewer)->getJson("$base/stores/$store")->assertForbidden();
    }

    private function account(string $role): int
    {
        $id = DB::table('users')->insertGetId(['name' => 'Synthetic retail account']);
        DB::table('auth_identities')->insert(['user_id' => $id, 'provider' => 'doran', 'provider_subject' => 'retail-'.$id, 'username' => 'retail-'.$id]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => $role, 'access_enabled' => true]);
        DB::table('onboarding_states')->insert(['user_id' => $id, 'status' => 'completed', 'session_generation' => 1, 'submitted_at' => now()]);

        return $id;
    }

    private function asAccount(int $id): self
    {
        return $this->withSession(['doran_fixture_candidate_id' => $id, 'doran_fixture_generation' => 1]);
    }
}
