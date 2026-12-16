<?php

namespace Tests\Feature\Fixtures\ODCS\Photo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PhotoTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/odcs/photo/requests';

    private int $orderer;

    private int $manager;

    private int $pic;

    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->orderer, $this->manager, $this->pic, $this->other] = array_map(fn () => $this->account(), range(1, 4));
        config(['app.local_portal_fixture' => true, 'app.photo_fixture' => ['manager' => $this->manager, 'crew' => [$this->pic]]]);
    }

    public function test_only_owner_reviews_current_moodboard_and_history_is_preserved(): void
    {
        $id = $this->createPhoto();
        $this->act($this->other, $id, 'assign', ['pic' => $this->pic])->assertForbidden();
        $this->act($this->manager, $id, 'assign', ['pic' => $this->pic])->assertOk();
        $this->act($this->other, $id, 'moodboard', ['reference' => 'board-a'])->assertForbidden();
        $this->act($this->pic, $id, 'moodboard', ['reference' => 'board-a'])->assertOk();
        $this->asAccount($this->other)->getJson(self::URL."/$id")->assertForbidden();
        $this->asAccount($this->orderer)->getJson(self::URL."/$id")->assertOk()->assertJsonPath('moodboards.0.reference', 'board-a');
        $this->act($this->other, $id, 'review', ['version' => 1, 'decision' => 'approve'])->assertForbidden();
        $this->act($this->orderer, $id, 'review', ['version' => 1, 'decision' => 'revise', 'note' => 'Synthetic feedback'])->assertOk();
        $this->act($this->pic, $id, 'moodboard', ['reference' => 'board-b'])->assertOk();
        $this->act($this->orderer, $id, 'review', ['version' => 1, 'decision' => 'approve'])->assertConflict();
        $this->act($this->orderer, $id, 'review', ['version' => 2, 'decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->act($this->pic, $id, 'moodboard', ['reference' => 'board-c'])->assertConflict();
        $this->asAccount($this->orderer)->getJson(self::URL."/$id")->assertOk()
            ->assertJsonPath('moodboards.0.decision', 'revise')->assertJsonPath('moodboards.0.note', 'Synthetic feedback')
            ->assertJsonPath('moodboards.1.reference', 'board-b')->assertJsonPath('moodboards.1.decision', 'approve');
        config(['app.photo_fixture' => null]);
        $this->asAccount($this->orderer)->getJson(self::URL."/$id")->assertNotFound();
    }

    public function test_shared_session_does_not_complete_tasks_and_only_orderer_accepts_result(): void
    {
        $id = $this->createPhoto();
        $agendaUrl = '/api/odcs/production/agendas';
        config(['app.video_fixture' => ['manager' => $this->manager, 'crew' => [$this->pic]]]);
        $videoUrl = '/api/odcs/video/requests';
        $video = $this->asAccount($this->other)->postJson($videoUrl, ['brief' => 'Fixture shooting', 'public' => false])->assertCreated()->json('id');
        foreach ([$this->other, $this->manager] as $actor) {
            $this->asAccount($actor)->postJson("$videoUrl/$video/brief-acc", ['version' => 1])->assertOk();
        }
        $this->asAccount($this->manager)->postJson("$videoUrl/$video/assign", ['scriptwriter' => $this->pic, 'shooter' => $this->pic, 'editor' => $this->pic, 'priority' => 1])->assertOk();
        $this->asAccount($this->pic)->postJson("$videoUrl/$video/plan", ['script' => 'Fixture script', 'shoot_on' => '2027-01-05', 'edit_on' => '2027-01-06', 'finalize_on' => '2027-01-07'])->assertOk();
        $this->asAccount($this->manager)->postJson("$videoUrl/$video/authorize")->assertOk();
        $this->act($this->manager, $id, 'assign', ['pic' => $this->pic])->assertOk();
        $payload = ['photos' => [$id], 'videos' => [$video], 'pic' => $this->pic, 'date' => '2027-01-05', 'starts_at' => '09:00', 'ends_at' => '10:00', 'location' => 'studio-a'];
        $this->asAccount($this->manager)->postJson($agendaUrl, $payload)->assertConflict();
        $this->act($this->pic, $id, 'moodboard', ['reference' => 'board-a'])->assertOk();
        $this->act($this->orderer, $id, 'review', ['version' => 1, 'decision' => 'approve'])->assertOk();
        $this->asAccount($this->other)->postJson($agendaUrl, $payload)->assertForbidden();
        $agenda = $this->asAccount($this->manager)->postJson($agendaUrl, $payload)->assertCreated()->json('id');
        $next = $this->createPhoto();
        $this->act($this->manager, $next, 'assign', ['pic' => $this->pic])->assertOk();
        $this->act($this->pic, $next, 'moodboard', ['reference' => 'board-next'])->assertOk();
        $this->act($this->orderer, $next, 'review', ['version' => 1, 'decision' => 'approve'])->assertOk();
        $overlap = array_replace($payload, ['photos' => [$next], 'starts_at' => '09:30']);
        unset($overlap['videos']);
        $this->asAccount($this->manager)->postJson($agendaUrl, $overlap)->assertConflict();
        $this->assertDatabaseCount('fixture_production_agendas', 1);
        $this->asAccount($this->other)->getJson("$agendaUrl/$agenda")->assertForbidden();
        $this->asAccount($this->pic)->getJson("$agendaUrl/$agenda")->assertOk()->assertJsonPath('photos', [$id])->assertJsonPath('videos', [$video]);
        $this->act($this->pic, $id, 'offer', ['reference' => 'result-a'])->assertConflict();
        $this->asAccount($this->other)->postJson("$agendaUrl/$agenda/finish")->assertForbidden();
        $this->asAccount($this->pic)->postJson("$agendaUrl/$agenda/finish", ['note' => 'Fixture session completed'])->assertOk()->assertJsonPath('status', 'done');
        $this->asAccount($this->orderer)->getJson(self::URL."/$id")->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('result', null);
        $this->asAccount($this->other)->getJson("$videoUrl/$video")->assertOk()->assertJsonPath('status', 'shooting');
        $this->act($this->pic, $id, 'offer', ['reference' => 'result-a'])->assertOk()->assertJsonPath('status', 'handoff');
        $this->act($this->other, $id, 'receive', ['reference' => 'result-a'])->assertForbidden();
        $this->act($this->orderer, $id, 'receive', ['reference' => 'wrong'])->assertConflict();
        $this->act($this->orderer, $id, 'receive', ['reference' => 'result-a'])->assertOk()->assertJsonPath('status', 'done');
        $receipt = $this->asAccount($this->orderer)->getJson(self::URL."/$id")->assertOk()->assertJsonPath('result', 'result-a');
        $this->assertNotNull($receipt->json('received_at'));
    }

    private function createPhoto(): int
    {
        return $this->asAccount($this->orderer)->postJson(self::URL, ['kind' => 'product', 'brief' => 'Synthetic product'])->assertCreated()->json('id');
    }

    private function act(int $actor, int $id, string $action, array $payload = [])
    {
        return $this->asAccount($actor)->postJson(self::URL."/$id/$action", $payload);
    }

    private function account(): int
    {
        $id = DB::table('users')->insertGetId(['name' => 'Synthetic photo account']);
        DB::table('auth_identities')->insert(['user_id' => $id, 'provider' => 'doran', 'provider_subject' => 'photo-'.$id, 'username' => 'photo-'.$id]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => 'member', 'access_enabled' => true]);
        DB::table('onboarding_states')->insert(['user_id' => $id, 'status' => 'completed', 'session_generation' => 1, 'submitted_at' => now()]);

        return $id;
    }

    private function asAccount(int $id): static
    {
        return $this->withSession(['doran_fixture_candidate_id' => $id, 'doran_fixture_generation' => 1]);
    }
}
