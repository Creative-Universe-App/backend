<?php

namespace Tests\Feature\Fixtures\ODCS\Design;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DesignExecutionTest extends TestCase
{
    use RefreshDatabase;

    private int $orderer;

    private int $designer;

    private int $reviewer;

    private const URL = '/api/odcs/design/requests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(9, 0));
        $this->orderer = $this->account('member');
        $this->designer = $this->account('creative_designer');
        $this->reviewer = $this->account('creative_designer');
        config(['app.local_portal_fixture' => true, 'app.design_fixture' => [
            'categories' => ['synthetic' => ['minutes' => 90, 'quadrant' => 1, 'revisions' => 1, 'designers' => [$this->designer]]],
            'execution' => ['reviewers' => [$this->reviewer]],
        ]]);
    }

    public function test_first_delivery_closes_sla_only_after_internal_approval_of_a_version_of_this_task(): void
    {
        $a = $this->queued('a');
        $b = $this->queued('b');
        $this->action($this->orderer, $a, 'start')->assertForbidden();
        $this->action($this->designer, $a, 'start')->assertOk()->assertJsonPath('status', 'working');
        $this->action($this->designer, $b, 'start')->assertConflict();
        $this->action($this->designer, $a, 'start')->assertConflict();
        $v1 = $this->version($a);
        $this->asAccount($this->orderer)->getJson(self::URL."/$a")->assertOk()->assertJsonPath('output', null);
        $this->asAccount($this->reviewer)->getJson(self::URL."/$a")->assertOk()->assertJsonPath('output.version_id', $v1);
        $this->action($this->orderer, $a, 'review-orderer', ['version_id' => $v1, 'decision' => 'approve'])->assertConflict();

        $this->action($this->designer, $b, 'start')->assertOk();
        $foreign = $this->version($b);
        $active = $this->queued('active');
        $otherDeadline = $this->action($this->designer, $active, 'start')->assertOk()->json('sla_due_at');
        $this->action($this->reviewer, $a, 'review-internal', ['version_id' => $foreign, 'decision' => 'approve'])->assertNotFound();
        $this->action($this->reviewer, $a, 'review-internal', ['version_id' => $v1, 'decision' => 'revise', 'reason' => 'Synthetic correction'])->assertOk();
        $this->assertDatabaseHas('fixture_design_requests', ['id' => $a, 'status' => 'internal_revision']);
        $this->assertDatabaseHas('fixture_design_requests', ['id' => $active, 'status' => 'paused', 'sla_due_at' => $otherDeadline]);
        $pause = DB::table('fixture_design_events')->where('request_id', $active)->where('event', 'paused_for_revision')->value('details');
        $this->assertSame($a, json_decode($pause, true, 512, JSON_THROW_ON_ERROR)['trigger_task_id']);
        $this->travel(80)->minutes();
        $this->action($this->designer, $a, 'start')->assertOk();
        $v2 = $this->version($a);
        $this->action($this->reviewer, $a, 'review-internal', ['version_id' => $v1, 'decision' => 'approve'])->assertConflict();
        $this->action($this->reviewer, $a, 'review-internal', ['version_id' => $v2, 'decision' => 'approve'])->assertOk()
            ->assertJsonPath('first_version_id', $v2)->assertJsonPath('sla_met', true)->assertJsonPath('minor_used', 0);
        $this->asAccount($this->orderer)->getJson(self::URL."/$a")->assertOk()->assertJsonPath('output.version_id', $v2)
            ->assertJsonPath('output.text', 'Synthetic output');
    }

    public function test_minor_revision_preserves_sla_and_softfile_handoff_requires_rating(): void
    {
        $task = $this->queued('minor');
        $first = $this->deliver($task);
        $this->action($this->orderer, $task, 'review-orderer', ['version_id' => $first, 'decision' => 'revise', 'kind' => 'minor', 'reason' => 'Fixture adjustment'])
            ->assertOk()->assertJsonPath('minor_used', 1);
        $this->travel(2)->hours();
        $second = $this->deliver($task);
        $this->assertDatabaseHas('fixture_design_requests', ['id' => $task, 'first_version_id' => $first, 'minor_used' => 1]);
        $this->action($this->orderer, $task, 'review-orderer', ['version_id' => $second, 'decision' => 'approve'])->assertOk()->assertJsonPath('sla_met', true);
        $this->action($this->designer, $task, 'handoff', ['version_id' => $second])->assertConflict();
        $this->action($this->orderer, $task, 'handoff-mode', ['mode' => 'print'])->assertUnprocessable();
        $this->action($this->orderer, $task, 'handoff-mode', ['mode' => 'softfile'])->assertOk();
        $this->action($this->designer, $task, 'handoff', ['version_id' => $first])->assertConflict();
        $this->action($this->designer, $task, 'handoff', ['version_id' => $second])->assertOk()->assertJsonPath('status', 'done');
        $this->asAccount($this->orderer)->postJson(self::URL, $this->payload('later'))->assertConflict();
        $this->action($this->orderer, $task, 'rating', ['stars' => 5])->assertOk()->assertJsonPath('rating', 5);
        $this->action($this->orderer, $task, 'rating', ['stars' => 4])->assertConflict();
        $this->asAccount($this->orderer)->postJson(self::URL, $this->payload('later'))->assertCreated();
    }

    public function test_approved_replacement_closes_origin_without_fabricating_handoff_and_shares_one_rating(): void
    {
        $origin = $this->queued('origin');
        $version = $this->deliver($origin);
        $this->action($this->orderer, $origin, 'review-orderer', ['version_id' => $version, 'decision' => 'revise', 'kind' => 'major', 'reason' => 'New scope'])
            ->assertOk()->assertJsonPath('status', 'replacement_needed');
        $this->action($this->orderer, $origin, 'propose-replacement', ['brief' => 'New synthetic brief'])->assertForbidden();
        $this->action($this->designer, $origin, 'propose-replacement', ['brief' => 'New synthetic brief'])->assertOk();
        $this->assertDatabaseCount('fixture_design_requests', 1);
        $result = $this->action($this->reviewer, $origin, 'decide-replacement', ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'done');
        $child = $result->json('replacement_id');
        $this->action($this->reviewer, $origin, 'decide-replacement', ['decision' => 'approve'])->assertConflict();
        $this->assertDatabaseCount('fixture_design_requests', 2);
        $this->assertDatabaseCount('fixture_conversations', 1);
        $this->assertDatabaseMissing('fixture_design_events', ['request_id' => $origin, 'event' => 'handoff_verified']);
        $this->action($this->orderer, $origin, 'rating', ['stars' => 5])->assertConflict();
        $this->asAccount($this->orderer)->postJson(self::URL, $this->payload('new-allowed'))->assertCreated();
        $this->action($this->designer, $child, 'acc')->assertOk();
        $second = $this->deliver($child);
        $this->action($this->orderer, $child, 'review-orderer', ['version_id' => $second, 'decision' => 'approve'])->assertOk();
        $this->action($this->orderer, $child, 'handoff-mode', ['mode' => 'softfile'])->assertOk();
        $this->action($this->designer, $child, 'handoff', ['version_id' => $second])->assertOk();
        $this->asAccount($this->orderer)->postJson(self::URL, $this->payload('now-blocked'))->assertConflict();
        $this->action($this->orderer, $child, 'rating', ['stars' => 4])->assertOk();
        $this->asAccount($this->orderer)->getJson(self::URL."/$origin")->assertOk()->assertJsonPath('rating', 4);
        $this->asAccount($this->orderer)->getJson(self::URL."/$child")->assertOk()->assertJsonPath('rating', 4);
        $this->assertSame(1, DB::table('fixture_design_requests')->whereNotNull('rating')->count());
        $this->assertSame(2, DB::table('fixture_design_requests')->where('status', 'done')->count());
    }

    public function test_reassign_closes_old_work_and_records_capacity_impact_before_restarting_sla(): void
    {
        $task = $this->queued('reassign');
        $other = $this->account('creative_designer');
        config(['app.design_fixture.categories.synthetic.designers' => [$this->designer, $other]]);
        $previousDue = $this->action($this->designer, $task, 'start')->assertOk()->json('sla_due_at');
        $this->travel(25)->minutes();
        $payload = ['designer_id' => $other, 'reason' => 'leave'];
        $this->action($this->orderer, $task, 'reassign', $payload)->assertForbidden();
        $this->action($this->reviewer, $task, 'reassign', $payload)->assertOk()->assertJsonPath('sla_due_at', null);
        $this->action($this->designer, $task, 'versions', ['output' => 'Stale'])->assertNotFound();
        $this->action($other, $task, 'start')->assertOk()->assertJsonPath('sla_due_at', now()->addMinutes(90)->format('Y-m-d H:i:s'));
        $event = DB::table('fixture_design_events')->where('request_id', $task)->where('event', 'reassigned')->first();
        $details = json_decode($event->details, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($this->reviewer, $event->actor_id);
        $this->assertSame($this->designer, $details['old_designer_id']);
        $this->assertSame($other, $details['new_designer_id']);
        $this->assertSame($previousDue, $details['old_sla_due_at']);
        $this->assertSame('working', $details['from']);
        $this->assertCount(1, $details['old_slots']);
        $this->assertCount(1, $details['new_slots']);
    }

    private function deliver(int $task): int
    {
        $this->action($this->designer, $task, 'start')->assertOk();
        $version = $this->version($task);
        $this->action($this->reviewer, $task, 'review-internal', ['version_id' => $version, 'decision' => 'approve'])->assertOk();

        return $version;
    }

    private function account(string $role): int
    {
        $id = DB::table('users')->insertGetId(['name' => 'Synthetic account']);
        DB::table('auth_identities')->insert(['user_id' => $id, 'provider' => 'doran', 'provider_subject' => 'execution-'.$id, 'username' => 'execution-'.$id]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => $role, 'access_enabled' => true]);
        DB::table('onboarding_states')->insert(['user_id' => $id, 'status' => 'completed', 'session_generation' => 1, 'submitted_at' => now()]);

        return $id;
    }

    private function queued(string $key): int
    {
        $id = $this->asAccount($this->orderer)->postJson(self::URL, $this->payload($key))->assertCreated()->json('id');
        $this->asAccount($this->designer)->postJson(self::URL."/$id/acc")->assertOk();

        return $id;
    }

    private function payload(string $key): array
    {
        return ['key' => $key, 'designer_id' => $this->designer,
            'category' => 'synthetic', 'title' => 'Fixture', 'brief' => 'Synthetic brief', 'mode' => 'auto'];
    }

    private function asAccount(int $id): self
    {
        return $this->withSession(['doran_fixture_candidate_id' => $id, 'doran_fixture_generation' => 1]);
    }

    private function action(int $actor, int $id, string $action, array $data = [])
    {
        return $this->asAccount($actor)->postJson(self::URL."/$id/$action", $data);
    }

    private function version(int $id): int
    {
        return $this->action($this->designer, $id, 'versions', ['output' => 'Synthetic output'])->assertCreated()->json('version_id');
    }
}
