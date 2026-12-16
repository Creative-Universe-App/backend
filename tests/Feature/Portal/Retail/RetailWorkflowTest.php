<?php

namespace Tests\Feature\Portal\Retail;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\InteractsWithDevelopmentPortal;

class RetailWorkflowTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_retail_branch_identity_and_corrections_preserve_catalog_history(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $root = '/api/portal/retail';
        $list = "$root/stores";
        $this->requestFrom('owner', 'GET', $list)->assertForbidden();
        $this->requestFrom('spv', 'GET', "$root/vendors")->assertOk()
            ->assertJsonPath('vendors.0.name', 'Fushion')->assertJsonPath('vendors.1.name', 'Mireco');
        $branch = ['key' => (string) Str::uuid(), 'name' => 'Example Branch', 'location' => 'Jakarta Mall Unit 1'];
        $this->requestFrom('spv', 'POST', $list, $branch)->assertForbidden();
        $this->requestFrom('manager', 'POST', $list, ['key' => (string) Str::uuid(), 'name' => 'Unidentified'])->assertUnprocessable();
        $first = $this->requestFrom('manager', 'POST', $list, $branch)->assertCreated()->json();
        $alias = ['key' => (string) Str::uuid(), 'name' => 'example  branch', 'location' => 'JAKARTA mall unit 1'];
        $this->requestFrom('manager', 'POST', $list, $alias)->assertOk()->assertJsonPath('id', $first['id']);

        $different = ['key' => (string) Str::uuid(), 'location' => 'Bandung Mall Unit 3'] + $branch;
        $this->requestFrom('manager', 'POST', $list, $different)->assertConflict()->assertJsonPath('candidates.0.id', $first['id']);
        $second = $this->requestFrom('manager', 'POST', $list, ['confirm_distinct' => true] + $different)->assertCreated()->json('id');
        $this->assertNotSame($first['id'], $second);
        $firstUrl = $list.'/'.$first['id'];
        $changes = [
            'revision' => 1, 'reason' => 'Verified branch rename', 'name' => 'Example Jakarta',
            'location' => 'Jakarta Mall Unit 1', 'official_branch_code' => 'JKT-01',
        ];
        $this->requestFrom('spv', 'PATCH', $firstUrl, $changes)->assertForbidden();
        $this->requestFrom('manager', 'PATCH', $firstUrl, $changes)->assertOk()
            ->assertJsonPath('code', $first['code'])->assertJsonPath('revision', 2);
        $this->requestFrom('manager', 'PATCH', $firstUrl, $changes)->assertOk()->assertJsonPath('revision', 2);
        $this->requestFrom('manager', 'PATCH', $firstUrl, ['name' => 'Stale name'] + $changes)->assertConflict();
        $this->requestFrom('manager', 'POST', $list, $branch)->assertOk()->assertJsonPath('id', $first['id']);
        $this->requestFrom('manager', 'POST', $list, $alias)->assertOk()->assertJsonPath('id', $first['id']);
        $this->requestFrom('manager', 'POST', $list, [
            'key' => (string) Str::uuid(), 'name' => 'Different official entry', 'official_branch_code' => 'jkt-01',
        ])->assertConflict()->assertJsonPath('candidates.0.id', $first['id']);
        $this->requestFrom('spv', 'GET', "$list?q=jkt-01")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $first['id']);
        $this->requestFrom('manager', 'PATCH', "$list/$second", ['reason' => 'Check duplicate', 'revision' => 1, 'name' => 'Other', 'official_branch_code' => 'JKT-01'])
            ->assertConflict()->assertJsonPath('candidates.0.id', $first['id']);
        $this->requestFrom('spv', 'GET', "$firstUrl/history")->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.previous_values.name', 'Example Branch')->assertJsonPath('data.0.new_values.name', 'Example Jakarta')
            ->assertJsonPath('data.0.actor_id', $manager);
        $owner = DB::table('auth_identities')->where('username', 'employee-three')->value('user_id');
        $grant = "$root/branding-access/$owner";
        $this->requestFrom('spv', 'PUT', $grant, ['granted' => true])->assertForbidden();
        $this->requestFrom('admin', 'PUT', $grant, ['granted' => true])->assertForbidden();
        $this->requestFrom('manager', 'PUT', $grant, ['granted' => true])->assertNoContent();
        $this->requestFrom('manager', 'PUT', $grant, ['granted' => true])->assertNoContent();
        $this->requestFrom('owner', 'GET', $firstUrl)->assertOk()->assertJsonPath('id', $first['id']);
        $this->requestFrom('owner', 'GET', "$root/vendors")->assertForbidden();
        $this->requestFrom('owner', 'PATCH', $firstUrl, $changes)->assertForbidden();
        $this->requestFrom('manager', 'PUT', $grant, ['granted' => false])->assertNoContent();
        $this->requestFrom('manager', 'PUT', $grant, ['granted' => false])->assertNoContent();
        $this->requestFrom('owner', 'GET', $firstUrl)->assertForbidden();
        $this->assertDatabaseCount('account_admin_events', 2);
        $this->assertSame(0, DB::table('user_permissions')->where('permission', 'retail.branding.view')->whereNull('ended_at')->count());
        $this->assertDatabaseCount('retail_stores', 2);
        $this->assertDatabaseCount('fixture_retail_stores', 0);
    }

    public function test_retail_openings_track_reschedules_stages_and_unique_monthly_store_counts(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06 08:00:00 Asia/Jakarta'));
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $root = '/api/portal/retail';
        $store = $this->requestFrom('manager', 'POST', "$root/stores", [
            'key' => (string) Str::uuid(), 'name' => 'Synthetic Store', 'location' => 'Jakarta Mall',
        ])->assertCreated()->json('id');
        $this->requestFrom('spv', 'GET', "$root/stores?unscheduled=1")->assertOk()->assertJsonPath('data.0.id', $store);
        $payload = ['key' => (string) Str::uuid(), 'scheduled' => '2026-12-04'];
        $id = $this->requestFrom('manager', 'POST', "$root/stores/$store/openings", $payload)->assertCreated()
            ->assertJsonPath('progress', null)->assertJsonPath('overdue', true)->json('id');
        $this->requestFrom('manager', 'POST', "$root/stores/$store/openings", $payload)->assertOk()->assertJsonPath('id', $id);
        $second = $this->requestFrom('manager', 'POST', "$root/stores/$store/openings", ['key' => (string) Str::uuid()] + $payload)
            ->assertCreated()->json('id');
        $this->requestFrom('spv', 'GET', "$root/timeline?year=2026&month=12")->assertOk()->assertJsonCount(12, 'months')
            ->assertJsonCount(2, 'openings')->assertJsonPath('months.11.total', 1)->assertJsonPath('total', 1);
        $this->requestFrom('spv', 'PATCH', "$root/openings/$id", ['revision' => 1, 'reason' => 'Forbidden edit'])->assertForbidden();
        $stages = [
            ['code' => 'branding', 'status' => 'complete', 'required' => true],
            ['code' => 'installation', 'status' => 'not_applicable', 'required' => true, 'note' => 'No onsite installation'],
            ['code' => 'publication', 'status' => 'active', 'required' => true, 'due' => '2026-12-05'],
        ];
        $data = ['revision' => 1, 'reason' => 'Opening progress', 'stages' => $stages];
        $this->requestFrom('manager', 'PATCH', "$root/openings/$id", ['status' => 'complete'] + $data)->assertConflict();
        $this->assertDatabaseCount('retail_opening_stages', 0);
        $this->requestFrom('manager', 'PATCH', "$root/openings/$id", $data)->assertOk()
            ->assertJsonPath('progress', 50)->assertJsonPath('in_progress', true)->assertJsonPath('overdue', true);
        $this->requestFrom('manager', 'PATCH', "$root/openings/$id", $data)->assertConflict();
        $this->requestFrom('manager', 'PATCH', "$root/openings/$id", [
            'revision' => 2, 'reason' => 'Moved to January', 'scheduled' => '2027-01-03',
        ])->assertOk()->assertJsonPath('id', $id)->assertJsonPath('progress', 50);
        $this->requestFrom('manager', 'POST', "$root/stores/$store/openings", $payload)->assertOk()->assertJsonPath('scheduled', '2027-01-03');
        $this->requestFrom('manager', 'PATCH', "$root/openings/$second", ['revision' => 1, 'status' => 'cancelled', 'reason' => 'Agenda cancelled'])->assertOk();
        $this->requestFrom('spv', 'GET', "$root/timeline?year=2026")->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('spv', 'GET', "$root/timeline?year=2027&month=1")->assertOk()->assertJsonPath('openings.0.id', $id)
            ->assertJsonPath('months.0.total', 1);
        $this->requestFrom('manager', 'PATCH', "$root/openings/$id", [
            'revision' => 3, 'status' => 'complete', 'reason' => 'Publication completed', 'actual' => '2026-12-06',
            'stages' => [['code' => 'publication', 'status' => 'complete', 'required' => true]],
        ])->assertOk()->assertJsonPath('progress', 100)->assertJsonPath('status', 'complete');
        $this->requestFrom('spv', 'GET', "$root/openings/$id/history")->assertOk()->assertJsonPath('data.1.previous_values.scheduled', '2026-12-04')
            ->assertJsonPath('data.1.new_values.scheduled', '2027-01-03')->assertJsonPath('data.1.actor_id', $manager);
        $this->requestFrom('spv', 'GET', "$root/stores/$store/openings")->assertOk()->assertJsonPath('total', 2);
        $this->assertDatabaseCount('fixture_retail_openings', 0);
    }

    public function test_retail_kv_creation_and_current_participant_access(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $designer = $this->submitCreative('designer', 'employee-two');
        $this->login('cc', 'employee-three');
        $this->requestFrom('cc', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $cc = DB::table('auth_identities')->where('username', 'employee-three')->value('user_id');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $store = $this->requestFrom('manager', 'POST', '/api/portal/retail/stores', [
            'key' => (string) Str::uuid(), 'name' => 'KV branch', 'location' => 'Jakarta',
        ])->assertCreated()->json('id');
        $vendor = DB::table('retail_vendors')->where('code', 'fushion')->value('id');
        $payload = ['key' => (string) Str::uuid(), 'store_id' => $store, 'vendor_id' => $vendor, 'assignees' => [$designer], 'cc' => [$cc]];
        $root = '/api/portal/retail/tasks';
        $this->requestFrom('cc', 'GET', '/api/portal/home')->assertOk()->assertJsonMissingPath('modules.retail_kv');
        $this->requestFrom('designer', 'POST', $root, $payload)->assertForbidden();
        $task = $this->requestFrom('manager', 'POST', $root, $payload)->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', $root, $payload)->assertOk()->assertJsonPath('id', $task);
        $this->requestFrom('manager', 'POST', $root, ['title' => 'Different'] + $payload)->assertConflict();
        $newBranch = [
            'key' => (string) Str::uuid(), 'vendor_id' => $vendor, 'assignees' => [$designer],
            'branch' => ['key' => (string) Str::uuid(), 'name' => 'New KV branch', 'location' => 'Bandung'],
        ];
        $newTask = $this->requestFrom('manager', 'POST', $root, $newBranch)->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', $root, $newBranch)->assertOk()->assertJsonPath('id', $newTask);
        $this->assertDatabaseHas('retail_stores', ['name' => 'New KV branch']);
        $ambiguous = [
            'key' => (string) Str::uuid(), 'vendor_id' => $vendor, 'assignees' => [$designer],
            'branch' => ['key' => (string) Str::uuid(), 'name' => 'New KV branch', 'location' => 'Another city'],
        ];
        $this->requestFrom('manager', 'POST', $root, $ambiguous)->assertConflict()->assertJsonPath('candidates.0.name', 'New KV branch');
        $this->assertDatabaseMissing('retail_stores', ['name' => 'New KV branch', 'location' => 'Another city']);
        $invalid = ['key' => (string) Str::uuid(), 'assignees' => [$cc], 'branch' => ['key' => (string) Str::uuid(), 'name' => 'Rollback branch', 'location' => 'Solo']] + $newBranch;
        $this->requestFrom('manager', 'POST', $root, $invalid)->assertUnprocessable();
        $this->assertDatabaseMissing('retail_stores', ['name' => 'Rollback branch']);
        $this->requestFrom('cc', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('modules.retail_kv.destination', $root);
        $this->requestFrom('cc', 'GET', "$root/$task")->assertOk();
        $notice = DB::table('notifications')->where(['type' => 'retail_kv_updated', 'target' => (string) $task])->value('id');
        $this->requestFrom('cc', 'POST', "/api/portal/notifications/$notice/open")->assertOk()->assertJsonPath('destination', "$root/$task");
        $this->requestFrom('cc', 'GET', "/api/portal/retail/stores/$store/tasks")->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('cc', 'PATCH', "$root/$task/people", ['cc' => []])->assertForbidden();
        $this->requestFrom('manager', 'PATCH', "$root/$task/people", ['cc' => []])->assertOk();
        $this->requestFrom('manager', 'PATCH', "$root/$task/people", ['cc' => []])->assertOk();
        $this->assertSame(1, DB::table('retail_kv_events')->where(['task_id' => $task, 'type' => 'people_changed'])->count());
        $this->requestFrom('cc', 'GET', '/api/portal/home')->assertOk()->assertJsonMissingPath('modules.retail_kv');
        $this->requestFrom('cc', 'GET', "$root/$task")->assertNotFound();
        $this->requestFrom('cc', 'POST', "/api/portal/notifications/$notice/open")->assertNotFound();
        $this->requestFrom('cc', 'GET', "/api/portal/retail/stores/$store/tasks")->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('designer', 'GET', "$root/$task")->assertOk()->assertJsonPath('history.1.type', 'people_changed');
        $upload = ['key' => (string) Str::uuid(), 'kind' => 'draft', 'file' => UploadedFile::fake()->createWithContent('draft.txt', 'draft content')];
        $this->requestFrom('designer', 'POST', "$root/$task/files", [
            'key' => (string) Str::uuid(), 'kind' => 'draft', 'file' => UploadedFile::fake()->createWithContent(str_repeat('a', 256), 'content'),
        ])->assertUnprocessable();
        $file = $this->requestFrom('designer', 'POST', "$root/$task/files", $upload)->assertCreated()->json('id');
        $this->requestFrom('cc', 'GET', "$root/$task/files/$file")->assertNotFound();
        $this->requestFrom('manager', 'PATCH', "$root/$task/people", ['cc' => [$cc]])->assertOk();
        $this->requestFrom('cc', 'GET', "$root/$task/files/$file")->assertOk()->assertSee('draft content');
        $this->requestFrom('manager', 'PATCH', "$root/$task/people", ['cc' => []])->assertOk();
        $this->requestFrom('cc', 'GET', "$root/$task/files/$file")->assertNotFound();
        $this->requestFrom('designer', 'GET', "$root/$task/files/$file")->assertOk()->assertSee('draft content');
        DB::table('retail_kv_files')->where('id', $file)->update(['encoded_contents' => base64_encode('corrupted')]);
        $this->requestFrom('designer', 'GET', "$root/$task/files/$file")->assertStatus(500);
        $this->requestFrom('designer', 'POST', "$root/$task/files", $upload)->assertConflict();
        $this->requestFrom('manager', 'POST', "$root/$task/status", [
            'key' => (string) Str::uuid(), 'status' => 'draft_approved', 'file_id' => $file, 'occurred_at' => now()->toDateTimeString(),
        ])->assertConflict();
        DB::table('retail_kv_files')->where('id', $file)->update(['encoded_contents' => base64_encode('draft content')]);
        $this->requestFrom('designer', 'POST', "$root/$task/files", $upload)->assertOk()->assertJsonPath('id', $file);
        $decision = ['key' => (string) Str::uuid(), 'status' => 'draft_approved', 'file_id' => $file, 'occurred_at' => now()->toDateTimeString()];
        $this->requestFrom('designer', 'POST', "$root/$task/status", $decision)->assertForbidden();
        $this->requestFrom('manager', 'POST', "$root/$task/status", $decision)->assertOk();
        $this->requestFrom('manager', 'POST', "$root/$task/status", $decision)->assertOk();
        $this->requestFrom('manager', 'POST', "$root/$task/status", ['key' => (string) Str::uuid(), 'status' => 'designing'])->assertOk();
        $design = $this->requestFrom('designer', 'POST', "$root/$task/files", [
            'key' => (string) Str::uuid(), 'kind' => 'design', 'file' => UploadedFile::fake()->createWithContent('design.txt', 'final design'),
        ])->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', "$root/$task/status", [
            'key' => (string) Str::uuid(), 'status' => 'design_approved', 'file_id' => $design, 'occurred_at' => now()->toDateTimeString(),
        ])->assertOk();
        $replacement = $this->requestFrom('designer', 'POST', "$root/$task/files", [
            'key' => (string) Str::uuid(), 'kind' => 'design', 'file' => UploadedFile::fake()->createWithContent('design-v2.txt', 'revised design'),
        ])->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', "$root/$task/status", [
            'key' => (string) Str::uuid(), 'status' => 'sent', 'file_id' => $design, 'occurred_at' => now()->toDateTimeString(),
        ])->assertConflict();
        $this->requestFrom('manager', 'POST', "$root/$task/status", [
            'key' => (string) Str::uuid(), 'status' => 'sent', 'file_id' => $replacement, 'occurred_at' => now()->toDateTimeString(),
        ])->assertConflict();
        $this->requestFrom('manager', 'POST', "$root/$task/status", [
            'key' => (string) Str::uuid(), 'status' => 'design_approved', 'file_id' => $replacement, 'occurred_at' => now()->toDateTimeString(),
        ])->assertOk();
        $this->requestFrom('manager', 'POST', "$root/$task/status", [
            'key' => (string) Str::uuid(), 'status' => 'sent', 'file_id' => $replacement, 'occurred_at' => now()->toDateTimeString(),
        ])->assertOk();
        $proof = ['key' => (string) Str::uuid(), 'kind' => 'proof', 'file' => UploadedFile::fake()->createWithContent('proof.txt', 'sent externally')];
        $this->requestFrom('designer', 'POST', "$root/$task/files", $proof)->assertForbidden();
        $proofId = $this->requestFrom('manager', 'POST', "$root/$task/files", $proof)->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', "$root/$task/files", $proof)->assertOk()->assertJsonPath('id', $proofId);
        $this->requestFrom('designer', 'GET', "$root/$task/files/$proofId")->assertOk()->assertSee('sent externally');
        $report = '/api/portal/retail/performance?from=2000-01-01&to=2099-12-31';
        $this->requestFrom('cc', 'GET', $report)->assertForbidden();
        $this->requestFrom('cc', 'GET', '/api/portal/home')->assertOk()->assertJsonMissingPath('modules.retail_performance');
        $this->requestFrom('manager', 'PUT', "/api/portal/retail/performance-access/$cc", ['granted' => true])->assertNoContent();
        $this->requestFrom('cc', 'GET', '/api/portal/home')->assertOk()
            ->assertJsonPath('modules.retail_performance.destination', '/api/portal/retail/performance')
            ->assertJsonPath('modules.retail_performance.required_query', ['from', 'to']);
        $this->requestFrom('cc', 'GET', $report)->assertOk()->assertJsonPath('total', 2)->assertJsonPath('no_deadline', 2);
        DB::table('retail_kv_tasks')->where('id', $task)->update(['created_at' => '2026-12-05 18:00:00', 'sent_at' => '2026-12-06 17:30:00', 'deadline' => '2026-12-06']);
        $this->requestFrom('cc', 'GET', '/api/portal/retail/performance?from=2026-12-06&to=2026-12-06')->assertOk()
            ->assertJsonPath('sent_late', 1);
        $this->requestFrom('cc', 'GET', '/api/portal/retail/performance?from=2026-12-06&to=2026-12-06&compare_from=2026-11-01&compare_to=2026-11-30')
            ->assertOk()->assertJsonPath('comparison.period.from', '2026-11-01')->assertJsonPath('comparison.total', 0)
            ->assertJsonPath('comparison.average_completion_seconds', null);
        $this->requestFrom('cc', 'GET', '/api/portal/retail/performance?from=2026-12-06&to=2026-12-06&compare_from=2026-11-01')->assertUnprocessable();
        $this->requestFrom('manager', 'PUT', "/api/portal/retail/performance-access/$cc", ['granted' => false])->assertNoContent();
        $this->requestFrom('cc', 'GET', $report)->assertForbidden();
        $this->assertDatabaseCount('retail_kv_tasks', 2);
    }

    public function test_retail_kv_reassignment_updates_file_and_notification_access(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $first = $this->submitCreative('first', 'employee-two');
        $second = $this->submitCreative('second', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $first, 'creative_designer')->assertOk();
        $this->approve('admin', $second, 'creative_designer')->assertOk();
        $this->requestFrom('manager', 'GET', '/api/portal/retail/designers')->assertOk()->assertJsonPath('total', 2);
        $this->requestFrom('first', 'GET', '/api/portal/retail/designers')->assertForbidden();
        $store = $this->requestFrom('manager', 'POST', '/api/portal/retail/stores', [
            'key' => (string) Str::uuid(), 'name' => 'Reassignment branch', 'location' => 'Surabaya',
        ])->assertCreated()->json('id');
        $root = '/api/portal/retail/tasks';
        $task = $this->requestFrom('manager', 'POST', $root, [
            'key' => (string) Str::uuid(), 'store_id' => $store,
            'vendor_id' => DB::table('retail_vendors')->where('code', 'fushion')->value('id'), 'assignees' => [$first],
        ])->assertCreated()->json('id');
        $notice = DB::table('notifications')->where(['type' => 'retail_kv_updated', 'target' => (string) $task])->value('id');
        $file = $this->requestFrom('first', 'POST', "$root/$task/files", [
            'key' => (string) Str::uuid(), 'kind' => 'draft', 'file' => UploadedFile::fake()->createWithContent('draft.txt', 'original'),
        ])->assertCreated()->json('id');
        $fileNotice = DB::table('notifications')->where(['type' => 'retail_kv_updated', 'target' => (string) $task])->orderByDesc('id')->value('id');
        $this->assertDatabaseHas('notification_recipients', ['notification_id' => $fileNotice, 'user_id' => $manager]);
        $this->requestFrom('manager', 'POST', "/api/portal/notifications/$fileNotice/open")->assertOk()->assertJsonPath('destination', "$root/$task");
        $this->requestFrom('manager', 'PATCH', "$root/$task/people", ['assignees' => [$second]])->assertOk();
        $this->requestFrom('first', 'GET', "$root/$task")->assertNotFound();
        $this->requestFrom('first', 'GET', "$root/$task/files/$file")->assertNotFound();
        $this->requestFrom('first', 'POST', "/api/portal/notifications/$notice/open")->assertNotFound();
        $this->requestFrom('second', 'GET', "$root/$task/files/$file")->assertOk()->assertSee('original');
        $this->requestFrom('second', 'POST', "$root/$task/files", [
            'key' => (string) Str::uuid(), 'kind' => 'draft', 'file' => UploadedFile::fake()->createWithContent('draft2.txt', 'revision'),
        ])->assertCreated()->assertJsonPath('version', 2);
        $this->requestFrom('manager', 'GET', "$root/$task")->assertOk()
            ->assertJsonPath('history.2.details.assignees.before', [$first])->assertJsonPath('history.2.details.assignees.after', [$second]);
        $this->requestFrom('manager', 'POST', "/api/portal/accounts/$second/transfer", [
            'department_code' => 'demo-business', 'reason' => 'Change of department',
        ])->assertNoContent();
        $this->requestFrom('second', 'GET', "$root/$task")->assertNotFound();
        $this->requestFrom('manager', 'GET', '/api/portal/retail/designers')->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('second', 'GET', "$root/$task/files/$file")->assertNotFound();
        $this->requestFrom('second', 'POST', "$root/$task/files", [
            'key' => (string) Str::uuid(), 'kind' => 'draft', 'file' => UploadedFile::fake()->createWithContent('draft3.txt', 'other'),
        ])->assertNotFound();
        $this->requestFrom('manager', 'GET', "$root/$task")->assertOk()->assertJsonPath('people.0.user_id', $second);
    }

    public function test_retail_kv_deadline_history_and_cancelled_report_counts(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06 10:00:00 Asia/Jakarta'));
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $designer = $this->submitCreative('designer', 'employee-two');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $store = $this->requestFrom('manager', 'POST', '/api/portal/retail/stores', [
            'key' => (string) Str::uuid(), 'name' => 'Report branch', 'location' => 'Semarang',
        ])->assertCreated()->json('id');
        $root = '/api/portal/retail/tasks';
        $task = $this->requestFrom('manager', 'POST', $root, [
            'key' => (string) Str::uuid(), 'store_id' => $store, 'deadline' => '2026-12-05',
            'vendor_id' => DB::table('retail_vendors')->where('code', 'mireco')->value('id'), 'assignees' => [$designer],
        ])->assertCreated()->json('id');
        $report = '/api/portal/retail/performance?from=2026-12-06&to=2026-12-06';
        $this->requestFrom('manager', 'GET', $report)->assertOk()->assertJsonPath('open_overdue', 1)->assertJsonPath('cancelled', 0);
        $deadline = ['deadline' => '2026-12-07', 'note' => 'Agreed change'];
        $this->requestFrom('designer', 'PATCH', "$root/$task/deadline", $deadline)->assertForbidden();
        $this->requestFrom('manager', 'PATCH', "$root/$task/deadline", $deadline)->assertOk();
        $this->requestFrom('manager', 'GET', $report)->assertOk()->assertJsonPath('open_overdue', 0);
        $this->requestFrom('manager', 'GET', "$root/$task")->assertOk()
            ->assertJsonPath('history.1.details.previous', '2026-12-05')->assertJsonPath('history.1.details.current', '2026-12-07');
        $cancel = ['key' => (string) Str::uuid(), 'status' => 'cancelled', 'note' => 'Request withdrawn'];
        $this->requestFrom('designer', 'POST', "$root/$task/status", $cancel)->assertForbidden();
        $this->requestFrom('manager', 'POST', "$root/$task/status", $cancel)->assertOk();
        $this->requestFrom('manager', 'POST', "$root/$task/status", $cancel)->assertOk();
        $this->requestFrom('manager', 'PATCH', "$root/$task/deadline", $deadline)->assertConflict();
        $this->requestFrom('manager', 'GET', $report)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('cancelled', 1)->assertJsonPath('open_overdue', 0)->assertJsonPath('on_time', 0)->assertJsonPath('sent_late', 0);
        $this->requestFrom('manager', 'GET', "$root/$task")->assertOk()->assertJsonPath('history.2.details.payload.note', 'Request withdrawn');
    }
}
