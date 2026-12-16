<?php

namespace Tests\Feature\Fixtures\ODCS\Design;

use App\Http\Controllers\Fixtures\ODCS\Design\DesignController;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DesignRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_briefs_affect_both_deadline_modes_without_booking_until_acc(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 4)->startOfDay());
        $orderer = $this->account('member');
        $designer = $this->account('creative_designer');
        $url = '/api/odcs/design/requests';
        $otherDesigner = $this->account('creative_designer');
        $payload = ['key' => 'one', 'designer_id' => $designer, 'category' => 'synthetic', 'title' => 'Fixture', 'brief' => 'Synthetic brief', 'mode' => 'auto'];
        $this->asAccount($orderer);
        $this->postJson($url, $payload)->assertNotFound();
        config(['app.local_portal_fixture' => true]);
        $this->postJson($url, $payload)->assertNotFound();
        config(['app.local_portal_fixture' => true, 'app.design_fixture' => [
            'categories' => ['synthetic' => ['minutes' => 240, 'quadrant' => 1, 'revisions' => 2, 'designers' => [$designer]]],
            'holidays' => ['2026-12-05'],
        ]]);
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('target_date', '2026-12-04')->json('id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('id', $id);
        $this->postJson($url, array_replace($payload, ['brief' => 'Different']))->assertConflict();
        $this->postJson($url, array_replace($payload, ['key' => 'two', 'mode' => 'manual', 'date' => '2026-12-04']))->assertUnprocessable();
        $second = $this->postJson($url, array_replace($payload, ['key' => 'two']))->assertCreated()->assertJsonPath('target_date', '2026-12-07')->json('id');
        $this->assertDatabaseCount('fixture_design_allocations', 0);
        $this->assertDatabaseCount('fixture_conversations', 0);
        $this->postJson("$url/$id/acc")->assertForbidden();
        $this->asAccount($otherDesigner);
        $this->postJson("$url/$id/acc")->assertNotFound();

        $this->asAccount($designer);
        $chat = $this->postJson("$url/$id/acc")->assertOk()->assertJsonPath('status', 'queued')->json('conversation_id');
        $this->postJson("$url/$id/acc")->assertOk()->assertJsonPath('conversation_id', $chat);
        $this->assertDatabaseCount('fixture_design_allocations', 1);
        $this->assertDatabaseHas('fixture_design_allocations', ['request_id' => $id, 'minutes' => 240, 'work_date' => '2026-12-04']);
        $this->assertDatabaseCount('fixture_conversations', 1);
        $this->assertDatabaseCount('fixture_conversation_members', 2);
        $this->postJson("$url/$second/acc")->assertOk()->assertJsonPath('target_date', '2026-12-07');
        $this->assertDatabaseHas('fixture_design_allocations', ['request_id' => $second, 'minutes' => 180, 'work_date' => '2026-12-04']);
        $this->assertDatabaseHas('fixture_design_allocations', ['request_id' => $second, 'minutes' => 60, 'work_date' => '2026-12-07']);
        $this->asAccount($orderer);
        $this->getJson("/api/communication/conversations/$chat/messages")->assertOk();
        $this->asAccount($otherDesigner);
        $this->getJson("/api/communication/conversations/$chat/messages")->assertNotFound();
    }

    public function test_acc_revalidates_a_manual_deadline_after_availability_changes(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 4)->startOfDay());
        $orderer = $this->account('member');
        $designer = $this->account('creative_designer');
        config(['app.local_portal_fixture' => true, 'app.design_fixture' => [
            'categories' => ['synthetic' => ['minutes' => 90, 'quadrant' => 1, 'revisions' => 2, 'designers' => [$designer]]],
        ]]);
        $url = '/api/odcs/design/requests';
        $this->asAccount($orderer);
        $id = $this->postJson($url, ['key' => 'manual', 'designer_id' => $designer, 'category' => 'synthetic',
            'title' => 'Fixture', 'brief' => 'Synthetic brief', 'mode' => 'manual', 'date' => '2026-12-07',
        ])->assertCreated()->json('id');
        $this->asAccount($designer);
        config(['app.design_fixture.unavailable' => [$designer => ['2026-12-07']]]);
        $this->postJson("$url/$id/acc")->assertUnprocessable();
        $this->assertDatabaseHas('fixture_design_requests', ['id' => $id, 'status' => 'pending', 'conversation_id' => null]);
        $this->assertDatabaseCount('fixture_design_allocations', 0);
        $this->assertDatabaseCount('fixture_conversations', 0);
    }

    public function test_overlapping_sqlite_accs_share_one_committed_allocation_and_chat(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $scratch = realpath(sys_get_temp_dir());
        $this->assertIsString($scratch);
        $file = tempnam($scratch, 'cu-be10-');
        $this->assertIsString($file);
        try {
            $this->assertSame($scratch, realpath(dirname($file)));
            $connection = array_replace(config('database.connections.sqlite'), [
                'url' => null, 'database' => $file, 'busy_timeout' => 1, 'foreign_key_constraints' => true,
            ]);
            config(['database.connections.design_a' => $connection, 'database.connections.design_b' => $connection]);
            DB::setDefaultConnection('design_a');
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'design_a']));
            $a = DB::connection('design_a');
            $b = DB::connection('design_b');
            $this->assertNotSame($a->getPdo(), $b->getPdo());
            $this->assertSame($a->selectOne('PRAGMA database_list')->file, $b->selectOne('PRAGMA database_list')->file);
            $this->assertSame(1, (int) $b->selectOne('PRAGMA foreign_keys')->foreign_keys);

            $orderer = $this->account('member');
            $designer = $this->account('creative_designer');
            config(['app.local_portal_fixture' => true, 'app.design_fixture' => [
                'categories' => ['synthetic' => ['minutes' => 90, 'quadrant' => 1, 'revisions' => 2, 'designers' => [$designer]]],
            ]]);
            $this->asAccount($orderer);
            $id = $this->postJson('/api/odcs/design/requests', ['key' => 'overlap', 'designer_id' => $designer,
                'category' => 'synthetic', 'title' => 'Fixture', 'brief' => 'Synthetic brief', 'mode' => 'auto',
            ])->assertCreated()->json('id');

            $this->asAccount($designer);
            $request = Request::create('/fixture', 'POST');
            $request->setLaravelSession(app('session')->driver());
            $accept = fn () => app(DesignController::class)->accept($request, $id)->getData(true);
            $a->beginTransaction();
            $first = $accept();
            DB::setDefaultConnection('design_b');
            try {
                $accept();
                $this->fail('Second connection accepted before the first committed.');
            } catch (QueryException $exception) {
                $this->assertSame(5, (int) $exception->errorInfo[1]);
            }
            $a->commit();
            $this->assertSame($first, $accept());
            $this->assertSame(1, $b->table('fixture_design_allocations')->count());
            $this->assertSame(1, $b->table('fixture_conversations')->count());
            $this->assertSame(2, $b->table('fixture_conversation_members')->count());
        } finally {
            DB::setDefaultConnection('sqlite');
            DB::purge('design_a');
            DB::purge('design_b');
            unlink($file);
        }
    }

    private function account(string $role): int
    {
        $id = DB::table('users')->insertGetId(['name' => 'Synthetic account']);
        DB::table('auth_identities')->insert(['user_id' => $id, 'provider' => 'doran', 'provider_subject' => 'design-'.$id, 'username' => 'design-'.$id]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => $role, 'access_enabled' => true]);
        DB::table('onboarding_states')->insert(['user_id' => $id, 'status' => 'completed', 'session_generation' => 1, 'submitted_at' => now()]);

        return $id;
    }

    private function asAccount(int $id): void
    {
        $this->withSession(['doran_fixture_candidate_id' => $id, 'doran_fixture_generation' => 1]);
    }
}
