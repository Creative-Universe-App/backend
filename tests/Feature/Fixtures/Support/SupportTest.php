<?php

namespace Tests\Feature\Fixtures\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_ordinary_ticket_has_one_claim_one_private_chat_and_status_history(): void
    {
        $url = '/api/support/tickets';
        $this->getJson('/api/support/guides')->assertNotFound();
        config(['app.local_portal_fixture' => true]);
        $this->getJson('/api/support/guides?q=login')->assertOk()->assertJsonCount(1);
        $this->postJson($url)->assertUnauthorized();
        $reporter = $this->admin('reporter');
        $input = ['key' => '836e6af1-f349-4784-bdb3-b41b14914a01', 'module' => 'account', 'summary' => 'Synthetic problem', 'description' => 'Synthetic detail'];
        $id = $this->postJson($url, $input)->assertCreated()->json('id');
        $this->postJson($url, $input)->assertOk()->assertJsonPath('id', $id);
        $ticket = $url.'/'.$id;
        $this->postJson($ticket.'/claim')->assertForbidden();
        $winner = $this->admin('winner');
        Exceptions::fake();
        $this->getJson('/api/support/queue')->assertOk()->assertJsonPath('0.id', $id);
        DB::unprepared("CREATE TEMP TRIGGER fixture_chat_failure BEFORE INSERT ON fixture_conversations BEGIN SELECT RAISE(ABORT, 'synthetic chat failure'); END");
        try {
            $this->postJson($ticket.'/claim')->assertServerError();
            $this->assertDatabaseHas('fixture_support_tickets', ['id' => $id, 'status' => 'open', 'assignee_user_id' => null, 'conversation_id' => null]);
            $this->assertDatabaseCount('fixture_support_events', 1);
        } finally {
            DB::unprepared('DROP TRIGGER fixture_chat_failure');
        }
        $chat = $this->postJson($ticket.'/claim')->assertOk()->assertJsonPath('status', 'in_progress')->json('conversation_id');
        $this->postJson($ticket.'/claim')->assertOk()->assertJsonPath('conversation_id', $chat);
        $this->admin('competitor');
        $this->postJson($ticket.'/claim')->assertConflict();
        $messages = '/api/communication/conversations/'.$chat.'/messages';
        $this->getJson($messages)->assertNotFound();
        $this->patchJson($ticket.'/status', ['status' => 'resolved', 'note' => 'Synthetic result'])->assertForbidden();
        $this->admin('winner');
        $this->patchJson($ticket.'/status', ['status' => 'waiting_for_information', 'note' => 'Synthetic question'])->assertOk();
        $this->patchJson($ticket.'/status', ['status' => 'in_progress', 'note' => 'Synthetic continuation'])->assertOk();
        $resolution = ['status' => 'resolved', 'note' => 'Synthetic result'];
        $this->patchJson($ticket.'/status', $resolution)->assertOk();
        $this->patchJson($ticket.'/status', $resolution)->assertOk();
        $this->patchJson($ticket.'/status', ['status' => 'in_progress', 'note' => 'Unauthorized reopening'])->assertConflict();
        $this->postJson($messages, ['key' => 'late', 'body' => 'Too late'])->assertConflict();
        $this->admin('reporter');
        $this->getJson($ticket)->assertOk()->assertJsonPath('assignee_user_id', $winner)
            ->assertJsonPath('history.0.status', 'open')->assertJsonPath('history.1.status', 'in_progress')
            ->assertJsonPath('history.2.status', 'waiting_for_information')->assertJsonPath('history.4.status', 'resolved');
        $this->getJson($messages)->assertOk();
        $this->assertDatabaseHas('fixture_support_tickets', ['id' => $id, 'reporter_user_id' => $reporter]);
        $this->assertDatabaseCount('fixture_conversations', 1);
        $this->assertDatabaseCount('fixture_support_events', 5);
        $this->admin('winner');
        DB::table('user_roles')->where('user_id', $winner)->update(['role' => 'member']);
        $this->getJson($messages)->assertNotFound();
    }

    public function test_login_report_is_submit_only_and_contact_never_links_an_account(): void
    {
        config(['app.local_portal_fixture' => true]);
        $url = '/api/support/login-tickets';
        $input = ['key' => '849b9e44-53ca-4382-9c18-3d2ceae78495', 'summary' => 'Synthetic login issue', 'email' => 'reporter@example.test', 'whatsapp' => '+12025550123'];
        $this->post($url, $input)->assertStatus(406);
        $this->postJson($url, $input + ['password' => 'not-accepted'])->assertUnprocessable();
        $result = $this->postJson($url, $input)->assertCreated()->json();
        $this->assertSame(['reference', 'message'], array_keys($result));
        $this->postJson($url, $input)->assertOk()->assertExactJson($result);
        $this->postJson($url, array_replace($input, ['summary' => 'Different report']))->assertConflict();
        $this->getJson($url.'/'.$result['reference'])->assertNotFound();
        $staff = '/api/support/login-queue';
        $this->getJson($staff)->assertUnauthorized();
        $id = $this->admin('login-operator');
        DB::table('users')->where('id', $id)->update(['email' => $input['email']]);
        $this->getJson('/api/support/tickets')->assertOk()->assertJsonPath('data', []);
        $this->getJson($staff)->assertOk()->assertJsonPath('0.reference', $result['reference'])->assertJsonMissingPath('0.email');
        $this->getJson($staff.'/'.$result['reference'])->assertOk()->assertJsonPath('email', $input['email'])->assertJsonPath('whatsapp', $input['whatsapp']);
        $this->assertDatabaseCount('fixture_support_login_tickets', 1);
        $this->assertDatabaseCount('fixture_conversations', 0);
    }

    public function test_operations_reads_sanitized_audit_and_never_runs_maintenance(): void
    {
        config(['app.local_portal_fixture' => true]);
        $url = '/api/support/operations';
        $this->getJson($url)->assertUnauthorized();
        $actor = $this->admin('audit-admin');
        $this->getJson('/api/auth/home')->assertOk()->assertJsonPath('modules.support', '/api/auth/home/modules/support');
        $this->getJson('/api/auth/home/modules/support')->assertOk()->assertJsonPath('module', 'support');
        $id = DB::table('fixture_support_tickets')->insertGetId([
            'reporter_user_id' => $actor, 'key' => '874311bf-bd5d-4de8-9587-0baeeca4f997', 'module' => 'account',
            'summary' => 'Synthetic private summary', 'description' => 'Synthetic private description',
        ]);
        DB::table('fixture_support_events')->insert([
            'ticket_id' => $id, 'actor_id' => $actor, 'status' => 'open', 'note' => 'Synthetic private note', 'created_at' => now(),
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('open_tickets', 1)
            ->assertJsonPath('services.database', 'available')->assertJsonPath('services.doran', 'not_checked')
            ->assertJsonPath('maintenance_actions', false);
        $this->getJson($url.'/audit')->assertOk()->assertJsonPath('0.ticket_id', $id)
            ->assertJsonPath('0.actor_id', $actor)->assertJsonPath('0.status', 'open')
            ->assertJsonMissingPath('0.note')->assertJsonMissingPath('0.summary');
        $this->postJson($url.'/maintenance', ['action' => 'reset'])->assertNotFound();
        $this->assertDatabaseCount('fixture_support_tickets', 1);
        $this->assertDatabaseCount('fixture_support_events', 1);
        DB::table('user_roles')->where('user_id', $actor)->update(['role' => 'member']);
        $this->getJson($url)->assertForbidden();
        $this->getJson($url.'/audit')->assertForbidden();
        $this->getJson('/api/auth/home')->assertOk()->assertJsonMissingPath('modules.admin');
        $this->getJson('/api/auth/home/modules/admin')->assertForbidden();
    }

    private function admin(string $name): int
    {
        if (Auth::guard('web')->check()) {
            $this->postJson('/api/auth/logout')->assertNoContent();
        }
        $id = DB::table('auth_identities')->where('username', $name)->value('user_id');
        if ($id === null) {
            $id = DB::table('users')->insertGetId(['name' => 'Synthetic '.$name]);
            DB::table('auth_identities')->insert([
                'user_id' => $id, 'provider' => 'local', 'provider_subject' => $name,
                'username' => $name, 'password_hash' => Hash::make('fixture-only'),
            ]);
            DB::table('user_roles')->insert(['user_id' => $id, 'role' => 'admin', 'access_enabled' => true]);
        }
        $this->postJson('/api/auth/login', ['username' => $name, 'password' => 'fixture-only'])->assertOk();

        return $id;
    }
}
