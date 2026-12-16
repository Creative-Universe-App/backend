<?php

namespace Tests\Feature\Fixtures\ODCS\Video;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VideoTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/odcs/video/requests';

    private int $orderer;

    private int $manager;

    private int $crew;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orderer = $this->account('member');
        $this->manager = $this->account('member');
        $this->crew = $this->account('creative_video');
        config(['app.local_portal_fixture' => true, 'app.video_fixture' => ['manager' => $this->manager, 'crew' => [$this->crew]]]);
    }

    public function test_both_parties_must_approve_the_current_brief_before_preproduction(): void
    {
        $id = $this->create();
        $this->act($this->crew, $id, 'brief-acc', ['version' => 1])->assertForbidden();
        $this->act($this->orderer, $id, 'brief-acc', ['version' => 1])->assertOk()->assertJsonPath('status', 'brief');
        $this->act($this->orderer, $id, 'brief', ['brief' => 'Replacement'])->assertOk()->assertJsonPath('brief_version', 2);
        $this->act($this->manager, $id, 'brief-acc', ['version' => 1])->assertConflict();
        $this->act($this->manager, $id, 'brief-acc', ['version' => 2])->assertOk()->assertJsonPath('status', 'brief');
        $this->act($this->orderer, $id, 'brief-acc', ['version' => 2])->assertOk()->assertJsonPath('status', 'preproduction');
        $this->act($this->orderer, $id, 'brief-acc', ['version' => 2])->assertOk();
        $this->assertDatabaseCount('fixture_video_brief_approvals', 3);
    }

    public function test_stage_pics_review_revisions_and_record_publication_after_handoff(): void
    {
        $id = $this->prepared(true);
        $other = $this->account('creative_video');
        $this->act($this->manager, $id, 'authorize')->assertOk()->assertJsonPath('status', 'shooting');
        $this->act($other, $id, 'shoot', ['reference' => 'footage-1'])->assertForbidden();
        $this->act($this->crew, $id, 'shoot', ['reference' => 'footage-1'])->assertOk();
        $v1 = $this->act($this->crew, $id, 'output', ['reference' => 'render-1'])->assertOk()->json('output_version');
        $this->asAccount($other)->getJson(self::URL."/$id")->assertForbidden();
        $this->asAccount($this->orderer)->getJson(self::URL."/$id")->assertOk()->assertJsonPath('output', null);
        $this->act($this->orderer, $id, 'handoff', ['version' => $v1])->assertConflict();
        $this->act($this->manager, $id, 'review', ['version' => $v1, 'decision' => 'revise', 'note' => 'Synthetic adjustment'])->assertOk()->assertJsonPath('status', 'editing');
        $v2 = $this->act($this->crew, $id, 'output', ['reference' => 'render-2'])->assertOk()->json('output_version');
        $this->act($this->manager, $id, 'review', ['version' => $v1, 'decision' => 'approve'])->assertConflict();
        $this->act($this->manager, $id, 'review', ['version' => $v2, 'decision' => 'approve'])->assertOk();
        $this->asAccount($this->orderer)->getJson(self::URL."/$id")->assertOk()->assertJsonPath('output.content', 'render-2');
        $this->act($this->orderer, $id, 'revise', ['version' => $v2, 'note' => 'Reshoot fixture'])->assertOk()->assertJsonPath('status', 'shooting');
        $this->asAccount($this->orderer)->getJson(self::URL."/$id")->assertOk()->assertJsonPath('output', null);
        $this->act($this->crew, $id, 'shoot', ['reference' => 'footage-2'])->assertOk();
        $v3 = $this->act($this->crew, $id, 'output', ['reference' => 'render-3'])->assertOk()->json('output_version');
        $this->act($this->manager, $id, 'review', ['version' => $v3, 'decision' => 'approve'])->assertOk();
        $this->act($this->orderer, $id, 'publish', ['reference' => 'synthetic-post'])->assertConflict();
        $this->act($this->crew, $id, 'handoff', ['version' => $v3])->assertForbidden();
        $this->act($this->orderer, $id, 'handoff', ['version' => $v3])->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('publication', 'pending');
        $this->act($this->orderer, $id, 'handoff', ['version' => $v3])->assertOk();
        $this->act($other, $id, 'publish', ['reference' => 'synthetic-post'])->assertForbidden();
        $this->act($this->crew, $id, 'publish', ['reference' => 'synthetic-post'])->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('publication', 'uploaded');
        $this->act($this->manager, $id, 'monitor', ['note' => 'Synthetic observation'])->assertOk()->assertJsonPath('publication', 'monitored');
        $this->assertDatabaseCount('fixture_video_outputs', 3);
    }

    public function test_optional_quota_keeps_full_task_waiting_and_allocates_once_at_authorization(): void
    {
        config(['app.video_fixture.accounts.synthetic' => ['2027-01' => 1]]);
        $first = $this->prepared(true, 'synthetic');
        $second = $this->prepared(true, 'synthetic');
        $this->assertDatabaseCount('fixture_video_quota', 0);
        $this->act($this->manager, $first, 'authorize')->assertOk()->assertJsonPath('status', 'shooting');
        $this->act($this->manager, $first, 'authorize')->assertOk();
        $this->act($this->manager, $second, 'authorize')->assertOk()->assertJsonPath('status', 'waiting_allocation');
        $this->assertDatabaseHas('fixture_video_quota', ['account' => 'synthetic', 'period' => '2027-01', 'allocated' => 1]);
        $this->assertDatabaseHas('fixture_video_tasks', ['id' => $first, 'quota_period' => '2027-01']);
        $this->assertDatabaseHas('fixture_video_tasks', ['id' => $second, 'quota_period' => null]);
        $this->act($this->crew, $first, 'shoot', ['reference' => 'footage'])->assertOk();
        $this->act($this->crew, $first, 'output', ['reference' => 'render'])->assertOk();
        $this->act($this->manager, $first, 'review', ['version' => 1, 'decision' => 'approve'])->assertOk();
        $this->act($this->orderer, $first, 'handoff', ['version' => 1])->assertOk();
        $this->assertDatabaseHas('fixture_video_quota', ['account' => 'synthetic', 'period' => '2027-01', 'allocated' => 1, 'used' => 1]);
        $this->act($this->manager, $second, 'authorize')->assertOk()->assertJsonPath('status', 'waiting_allocation');
    }

    public function test_fixture_is_opt_in_and_rejects_unknown_accounts(): void
    {
        $this->asAccount($this->orderer)->postJson(self::URL, ['brief' => 'Synthetic', 'public' => true, 'account' => 'unknown'])->assertUnprocessable();
        config(['app.video_fixture' => null]);
        $this->asAccount($this->orderer)->postJson(self::URL, ['brief' => 'Synthetic', 'public' => false])->assertNotFound();
    }

    private function create(bool $public = false, ?string $account = null): int
    {
        return $this->asAccount($this->orderer)->postJson(self::URL, ['brief' => 'Synthetic', 'public' => $public, 'account' => $account])->assertCreated()->json('id');
    }

    private function prepared(bool $public, ?string $account = null): int
    {
        $id = $this->create($public, $account);
        $this->act($this->orderer, $id, 'brief-acc', ['version' => 1])->assertOk();
        $this->act($this->manager, $id, 'brief-acc', ['version' => 1])->assertOk();
        $this->act($this->manager, $id, 'assign', ['scriptwriter' => $this->crew, 'shooter' => $this->crew, 'editor' => $this->crew, 'uploader' => $this->crew, 'priority' => 1])->assertOk();
        $this->act($this->crew, $id, 'plan', ['script' => 'Synthetic script', 'shoot_on' => '2027-01-05', 'edit_on' => '2027-01-06', 'finalize_on' => '2027-01-07'])->assertOk();

        return $id;
    }

    private function account(string $role): int
    {
        $id = DB::table('users')->insertGetId(['name' => 'Synthetic video account']);
        DB::table('auth_identities')->insert(['user_id' => $id, 'provider' => 'doran', 'provider_subject' => 'video-'.$id, 'username' => 'video-'.$id]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => $role, 'access_enabled' => true]);
        DB::table('onboarding_states')->insert(['user_id' => $id, 'status' => 'completed', 'session_generation' => 1, 'submitted_at' => now()]);

        return $id;
    }

    private function asAccount(int $id): self
    {
        return $this->withSession(['doran_fixture_candidate_id' => $id, 'doran_fixture_generation' => 1]);
    }

    private function act(int $actor, int $id, string $action, array $data = [])
    {
        return $this->asAccount($actor)->postJson(self::URL."/$id/$action", $data);
    }
}
