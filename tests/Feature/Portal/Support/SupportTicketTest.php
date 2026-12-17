<?php

namespace Tests\Feature\Portal\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithDevelopmentPortal;
use Tests\TestCase;

class SupportTicketTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_regular_support_intake_is_private_and_idempotent(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $root = '/api/portal/support/tickets';
        $input = ['key' => (string) Str::uuid(), 'module' => 'portal', 'summary' => 'Synthetic issue', 'description' => 'Synthetic details'];
        $this->requestFrom('member', 'POST', $root, $input)->assertForbidden();
        $this->requestFrom('member', 'GET', '/api/portal/support/guides')->assertForbidden();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $id = $this->requestFrom('member', 'POST', $root, $input)->assertCreated()->json('id');
        $this->requestFrom('member', 'GET', '/api/portal/support/guides?q=WhatsApp')->assertOk()->assertJsonPath('guides.0.topic', 'login')->assertJsonCount(1, 'guides');
        $this->requestFrom('member', 'POST', $root, $input)->assertOk()->assertJsonPath('id', $id);
        $this->requestFrom('member', 'POST', $root, ['summary' => 'Changed'] + $input)->assertConflict();
        $this->login('admin', 'sample-admin');
        $this->requestFrom('admin', 'GET', $root)->assertOk()->assertJsonCount(0, 'data');
        $this->requestFrom('member', 'GET', "$root/queue")->assertForbidden();
        $this->requestFrom('admin', 'GET', "$root/queue?status=open&q=$id")->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('admin', 'GET', "$root/$id")->assertOk()->assertJsonPath('description', $input['description']);
        DB::table('support_events')->where('ticket_id', $id)->update(['note' => 'Private staff note']);
        $this->requestFrom('member', 'GET', "$root/$id")->assertOk()->assertJsonMissingPath('history.0.note');
        $this->login('other', 'employee-two');
        $this->requestFrom('other', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->requestFrom('other', 'GET', "$root/$id")->assertNotFound();
        $this->requestFrom('member', 'GET', $root)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertDatabaseCount('support_events', 1);
        DB::unprepared("CREATE TRIGGER reject_support_conversation BEFORE INSERT ON conversation_members BEGIN SELECT RAISE(ABORT, 'synthetic chat failure'); END");
        $this->requestFrom('admin', 'POST', "$root/$id/claim")->assertInternalServerError();
        $this->assertDatabaseHas('support_tickets', ['id' => $id, 'status' => 'open', 'assignee_user_id' => null, 'conversation_id' => null]);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('support_events', 1);
        DB::unprepared('DROP TRIGGER reject_support_conversation');
        $conversation = $this->requestFrom('admin', 'POST', "$root/$id/claim")->assertCreated()->json('conversation_id');
        $this->requestFrom('admin', 'POST', "$root/$id/claim")->assertOk()->assertJsonPath('conversation_id', $conversation);
        $this->requestFrom('admin', 'GET', "$root/queue?assigned_to_me=1&status=processing")->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('admin', 'GET', "$root/summary")->assertOk()->assertJsonPath('regular.processing', 1)->assertJsonPath('assigned_regular_active', 1);
        $this->requestFrom('member', 'GET', "$root/summary")->assertForbidden();
        $this->requestFrom('member', 'GET', "$root?status=resolved")->assertOk()->assertJsonCount(0, 'data');
        $this->requestFrom('member', 'GET', "$root?status=processing&q=$id")->assertOk()->assertJsonPath('data.0.id', $id);
        $this->requestFrom('member', 'POST', "/api/portal/messages/conversations/$conversation/messages", ['client_send_id' => (string) Str::uuid(), 'body' => 'Synthetic reply'])->assertCreated();
        $decision = ['key' => (string) Str::uuid(), 'status' => 'resolved', 'note' => 'Synthetic resolution'];
        $this->requestFrom('admin', 'PATCH', "$root/$id/status", ['key' => (string) Str::uuid(), 'status' => 'waiting', 'note' => 'Please clarify'])->assertOk();
        $this->requestFrom('admin', 'GET', "$root/$id")->assertOk()->assertJsonPath('reporter_replied', false);
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('required_actions.0.ticket_id', $id)->assertJsonPath('support_tickets', $root);
        $this->requestFrom('member', 'POST', "/api/portal/messages/conversations/$conversation/messages", ['client_send_id' => (string) Str::uuid(), 'body' => 'Clarification'])->assertCreated();
        $this->requestFrom('admin', 'GET', "$root/$id")->assertOk()->assertJsonPath('reporter_replied', true);
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonCount(0, 'required_actions');
        $this->requestFrom('member', 'PATCH', "$root/$id/status", $decision)->assertForbidden();
        $this->requestFrom('admin', 'PATCH', "$root/$id/status", $decision)->assertOk();
        $this->requestFrom('admin', 'PATCH', "$root/$id/status", $decision)->assertOk();
        $this->assertSame(3, DB::table('notifications')->where('type', 'support_updated')->count());
        $notification = DB::table('notifications')->where('type', 'support_updated')->latest('id')->value('id');
        $this->requestFrom('member', 'POST', "/api/portal/notifications/$notification/open")->assertOk()->assertJsonPath('destination', "$root/$id");
        $this->requestFrom('member', 'POST', "/api/portal/messages/conversations/$conversation/messages", ['client_send_id' => (string) Str::uuid(), 'body' => 'After closure'])->assertForbidden();
        $this->requestFrom('member', 'GET', "$root/$id")->assertOk()->assertJsonPath('history.3.public_note', 'Synthetic resolution');
        $this->artisan('dev:provision-admin support-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->login('support', 'support-admin');
        $assignee = DB::table('auth_identities')->where('username', 'support-admin')->value('user_id');
        $assignment = ['key' => (string) Str::uuid(), 'action' => 'reopen', 'assignee_id' => $assignee, 'reason' => 'Same issue', 'summary' => 'Continue investigation'];
        $this->requestFrom('admin', 'POST', "$root/$id/assignment", $assignment)->assertOk()->assertJsonPath('conversation_id', $conversation);
        $this->requestFrom('admin', 'POST', "$root/$id/assignment", $assignment)->assertOk();
        $this->requestFrom('admin', 'GET', "/api/portal/messages/conversations/$conversation/messages")->assertNotFound();
        $this->requestFrom('support', 'GET', '/api/portal/messages/conversations')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $conversation);
        $this->requestFrom('support', 'POST', "/api/portal/messages/conversations/$conversation/messages", ['client_send_id' => (string) Str::uuid(), 'body' => 'Reopened'])->assertCreated();
        $upload = ['client_send_id' => (string) Str::uuid(), 'attachment' => UploadedFile::fake()->createWithContent('evidence.txt', 'Chat evidence')];
        $message = $this->requestFrom('support', 'POST', "/api/portal/messages/conversations/$conversation/messages", $upload)->assertCreated()->json('id');
        $recipient = DB::table('notifications')->join('notification_recipients', 'notification_recipients.notification_id', '=', 'notifications.id')
            ->where('event_key', "support-message:$message")->value('user_id');
        $this->assertSame(DB::table('auth_identities')->where('username', 'employee-one')->value('user_id'), $recipient);
        $this->assertSame('Chat evidence', $this->requestFrom('member', 'GET', "/api/portal/messages/conversations/$conversation/messages/$message/attachment")->assertOk()->getContent());
        $this->requestFrom('admin', 'GET', "/api/portal/messages/conversations/$conversation/messages/$message/attachment")->assertNotFound();
        $this->requestFrom('member', 'GET', "/api/portal/messages/conversations/$conversation/media")->assertOk()
            ->assertJsonPath('data.0.filename', 'evidence.txt')->assertJsonPath('data.0.byte_size', 13);
        $this->requestFrom('admin', 'GET', "/api/portal/messages/conversations/$conversation/media")->assertNotFound();
        $contextInput = ['key' => (string) Str::uuid(), 'context_conversation_id' => $conversation] + $input;
        $contextTicket = $this->requestFrom('member', 'POST', $root, $contextInput)->assertCreated()->json('id');
        $this->requestFrom('member', 'GET', "$root/$contextTicket")->assertOk()->assertJsonPath('context.available', true);
        $this->requestFrom('admin', 'GET', "$root/$contextTicket")->assertOk()->assertJsonPath('context.available', false)->assertJsonPath('context.destination', null);
        $this->requestFrom('other', 'POST', $root, ['key' => (string) Str::uuid()] + $contextInput)->assertUnprocessable();
        $handoff = ['key' => (string) Str::uuid(), 'reason' => 'Need assistance', 'summary' => 'Synthetic handoff summary'];
        $event = $this->requestFrom('support', 'POST', "$root/$id/handoff-request", $handoff)->assertCreated()->json('id');
        $this->requestFrom('support', 'POST', "$root/$id/handoff-request", $handoff)->assertOk()->assertJsonPath('id', $event);
        $this->requestFrom('member', 'POST', "$root/$id/handoff-request", $handoff)->assertForbidden();
        $this->assertDatabaseHas('support_tickets', ['id' => $id, 'assignee_user_id' => $assignee, 'status' => 'processing']);
        $this->assertDatabaseCount('fixture_support_tickets', 0);
        $fileInput = ['key' => (string) Str::uuid()] + $input;
        $fileInput['attachment'] = UploadedFile::fake()->createWithContent('evidence.txt', 'Synthetic evidence');
        $withFile = $this->requestFrom('member', 'POST', $root, $fileInput)->assertCreated()->json('id');
        $this->assertSame('Synthetic evidence', $this->requestFrom('member', 'GET', "$root/$withFile/attachment")->assertOk()->getContent());
        $this->requestFrom('other', 'GET', "$root/$withFile/attachment")->assertNotFound();
        $fileInput['attachment'] = UploadedFile::fake()->createWithContent('evidence.txt', 'Different evidence');
        $this->requestFrom('member', 'POST', $root, $fileInput)->assertConflict();
    }

    public function test_login_ticket_is_submit_only_and_contact_access_follows_the_current_assignee(): void
    {
        $this->setUpPortal();
        $intake = '/api/portal/support/login-tickets';
        $queue = '/api/portal/support/login-queue';
        $input = [
            'key' => (string) Str::uuid(), 'summary' => 'Synthetic login report',
            'email' => 'synthetic@example.invalid', 'whatsapp' => '+12025550178',
        ];
        $this->post($intake, $input)->assertStatus(406);
        $this->assertDatabaseCount('support_login_tickets', 0);
        $this->requestFrom('public', 'POST', $intake, $input + ['password' => 'synthetic-do-not-store'])->assertUnprocessable();
        $reference = $this->requestFrom('public', 'POST', $intake, $input)->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonMissingPath('email')->json('reference');
        $this->requestFrom('public', 'POST', $intake, $input)->assertOk()->assertJsonPath('reference', $reference);
        $this->requestFrom('public', 'POST', $intake, array_replace($input, ['summary' => 'Different report']))->assertConflict();
        $ticket = "$queue/$reference";
        $this->requestFrom('public', 'GET', $ticket)->assertUnauthorized();
        $this->assertDatabaseCount('fixture_support_login_tickets', 0);
        $this->assertDatabaseCount('fixture_conversations', 0);

        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $this->login('admin', 'sample-admin');
        $admin = DB::table('auth_identities')->where('username', 'sample-admin')->value('user_id');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->requestFrom('manager', 'GET', $queue)->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('admin', 'GET', "$queue?status=open&q=Synthetic")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonMissingPath('data.0.email');
        $this->requestFrom('manager', 'GET', $ticket)->assertNotFound();

        $claim = ['key' => (string) Str::uuid(), 'assignee_id' => $manager];
        $this->requestFrom('admin', 'POST', "$ticket/assign", $claim)->assertOk()->assertJsonPath('status', 'in_progress');
        $this->requestFrom('admin', 'POST', "$ticket/assign", $claim)->assertOk();
        $notice = DB::table('notifications')->where('type', 'login_ticket_assigned')->value('id');
        $this->requestFrom('manager', 'POST', "/api/portal/notifications/$notice/open")->assertOk()->assertJsonPath('destination', $ticket);
        $this->requestFrom('admin', 'POST', "$ticket/assign", array_replace($claim, ['assignee_id' => $spv]))->assertConflict();
        $this->requestFrom('manager', 'GET', $ticket)->assertOk()->assertJsonPath('ticket.email', 'synthetic@example.invalid');
        $this->requestFrom('spv', 'GET', $ticket)->assertNotFound();
        $this->requestFrom('manager', 'POST', "$ticket/follow-up", [
            'key' => (string) Str::uuid(), 'channel' => 'email', 'summary' => 'Synthetic manual follow-up',
        ])->assertOk();
        $this->requestFrom('manager', 'POST', "$ticket/request-handoff", [
            'key' => (string) Str::uuid(), 'reason' => 'Synthetic scheduling issue', 'summary' => 'Synthetic handoff summary',
        ])->assertOk();
        $this->requestFrom('manager', 'POST', "$ticket/assign", $claim)->assertForbidden();
        $handoff = ['key' => (string) Str::uuid(), 'assignee_id' => $spv, 'reason' => 'Synthetic reassignment', 'summary' => 'Synthetic pending issue'];
        DB::unprepared("CREATE TRIGGER reject_login_ticket_history BEFORE INSERT ON support_login_ticket_events WHEN NEW.action = 'assign' BEGIN SELECT RAISE(ABORT, 'synthetic ticket history failure'); END");
        $this->requestFrom('admin', 'POST', "$ticket/assign", $handoff)->assertInternalServerError();
        $this->requestFrom('manager', 'GET', $ticket)->assertOk()->assertJsonPath('ticket.assignee_id', $manager);
        DB::unprepared('DROP TRIGGER reject_login_ticket_history');
        $this->requestFrom('admin', 'POST', "$ticket/assign", $handoff)->assertOk()->assertJsonPath('assignee_id', $spv);
        $this->requestFrom('manager', 'GET', $ticket)->assertNotFound();
        $this->requestFrom('manager', 'POST', "/api/portal/notifications/$notice/open")->assertNotFound()
            ->assertJsonPath('code', 'target_unavailable')->assertJsonMissingPath('destination');
        $this->requestFrom('spv', 'GET', $ticket)->assertOk()->assertJsonPath('ticket.whatsapp', '+12025550178');

        $this->requestFrom('spv', 'POST', "$ticket/status", [
            'key' => (string) Str::uuid(), 'status' => 'waiting_for_information', 'summary' => 'Synthetic request for clarification',
        ])->assertOk();
        $resolve = ['key' => (string) Str::uuid(), 'status' => 'resolved', 'summary' => 'Synthetic resolution'];
        $this->requestFrom('spv', 'POST', "$ticket/status", $resolve)->assertOk()->assertJsonPath('status', 'resolved');
        $this->requestFrom('spv', 'POST', "$ticket/status", $resolve)->assertOk();
        $this->requestFrom('admin', 'POST', "$ticket/reopen", [
            'key' => (string) Str::uuid(), 'assignee_id' => $admin, 'reason' => 'Synthetic issue recurred',
        ])->assertOk()->assertJsonPath('status', 'in_progress');
        $this->requestFrom('spv', 'GET', $ticket)->assertNotFound();
        $this->assertDatabaseCount('support_login_tickets', 1);
        $this->assertDatabaseCount('support_login_ticket_events', 7);
        $this->assertDatabaseCount('fixture_conversations', 0);
    }
}
