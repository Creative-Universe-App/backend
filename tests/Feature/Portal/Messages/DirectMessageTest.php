<?php

namespace Tests\Feature\Portal\Messages;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithDevelopmentPortal;
use Tests\TestCase;

class DirectMessageTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

    public function test_direct_messages_are_idempotent_and_current_roles_control_writing(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $this->login('member', 'employee-two');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $member = DB::table('auth_identities')->where('username', 'employee-two')->value('user_id');
        $this->login('outside', 'employee-three');
        $this->requestFrom('outside', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $conversations = '/api/portal/messages/conversations';
        $this->requestFrom('member', 'GET', '/api/portal/messages/contacts')->assertForbidden();
        $this->requestFrom('member', 'POST', $conversations, ['recipient_id' => $manager])->assertForbidden();
        $this->requestFrom('manager', 'GET', '/api/portal/messages/contacts?q=Synthetic')->assertOk()
            ->assertJsonFragment(['id' => $member])->assertJsonMissingPath('data.0.whatsapp_number');
        $conversation = $this->requestFrom('manager', 'POST', $conversations, ['recipient_id' => $member])->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', $conversations, ['recipient_id' => $member])->assertOk()->assertJsonPath('id', $conversation);
        $this->assertDatabaseCount('conversations', 1);
        $messages = "$conversations/$conversation/messages";
        $this->requestFrom('outside', 'GET', $messages)->assertNotFound();
        $this->requestFrom('member', 'PATCH', "$conversations/$conversation/preferences", ['muted' => true, 'archived' => true])->assertNoContent();
        $this->requestFrom('member', 'GET', "$conversations?archived=1")->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('manager', 'GET', "$conversations?archived=1")->assertOk()->assertJsonPath('total', 0);

        $payload = ['client_send_id' => (string) Str::uuid(), 'body' => 'Synthetic message'];
        $message = $this->requestFrom('manager', 'POST', $messages, $payload)->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', $messages, $payload)->assertOk()->assertJsonPath('id', $message);
        $this->requestFrom('manager', 'POST', $messages, array_replace($payload, ['body' => 'Different body']))->assertConflict();
        $notice = DB::table('notifications')->where('type', 'direct_message')->value('id');
        $this->assertDatabaseHas('notification_recipients', ['notification_id' => $notice, 'user_id' => $member]);
        $this->assertDatabaseMissing('notification_broadcast_deliveries', ['notification_id' => $notice, 'user_id' => $member]);
        $this->requestFrom('member', 'GET', $messages)->assertOk()->assertJsonPath('data.0.body', 'Synthetic message');
        $this->requestFrom('member', 'GET', $conversations)->assertOk()->assertJsonPath('data.0.unread_count', 1);
        $this->requestFrom('member', 'POST', "$conversations/$conversation/read", ['message_id' => $message + 100])->assertNotFound();
        $this->requestFrom('member', 'POST', "$conversations/$conversation/read", ['message_id' => $message])->assertNoContent();
        $this->requestFrom('member', 'GET', $conversations)->assertOk()->assertJsonPath('data.0.unread_count', 0);
        $this->requestFrom('member', 'POST', "/api/portal/notifications/$notice/open")->assertOk()->assertJsonPath('destination', "$messages/$message");
        $this->requestFrom('member', 'GET', "$messages/$message")->assertOk()->assertJsonPath('id', $message)->assertJsonPath('body', 'Synthetic message');
        $this->requestFrom('outside', 'GET', "$messages/$message")->assertNotFound();
        $this->requestFrom('member', 'POST', '/api/portal/logout')->assertNoContent();
        $this->login('member', 'employee-two');
        $resume = "/api/portal/home?target_type=notification&target_id=$notice";
        $this->requestFrom('member', 'GET', $resume)->assertOk()->assertJsonPath('resume.destination', "$messages/$message");

        $this->requestFrom('member', 'POST', $messages, ['client_send_id' => (string) Str::uuid(), 'body' => 'Synthetic reply'])->assertCreated();
        $this->requestFrom('manager', 'GET', "$messages?after=$message")->assertOk()->assertJsonPath('data.0.body', 'Synthetic reply');
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$manager/transfer", [
            'department_code' => 'demo-business', 'reason' => 'Synthetic departure',
        ])->assertNoContent();
        $this->requestFrom('member', 'POST', $messages, ['client_send_id' => (string) Str::uuid(), 'body' => 'No longer permitted'])->assertForbidden();
        $this->requestFrom('manager', 'GET', $messages)->assertOk()->assertJsonPath('total', 2);
        DB::table('messages')->where('id', $message)->delete();
        $this->requestFrom('member', 'GET', $resume)->assertOk()->assertJsonPath('resume.destination', $messages);
        $this->requestFrom('outside', 'GET', $resume)->assertOk()->assertJsonPath('resume.status', 'unavailable');
        $this->assertDatabaseCount('fixture_messages', 0);
    }

    public function test_message_references_recheck_conversation_and_object_access(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $this->login('member', 'employee-two');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $member = DB::table('auth_identities')->where('username', 'employee-two')->value('user_id');
        $candidate = $this->submitCreative('candidate', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $tickets = '/api/portal/support/tickets';
        $ticket = $this->requestFrom('member', 'POST', $tickets, [
            'key' => (string) Str::uuid(), 'module' => 'portal', 'summary' => 'Synthetic issue', 'description' => 'Synthetic details',
        ])->assertCreated()->json('id');
        $root = '/api/portal/messages/conversations';
        $conversation = $this->requestFrom('manager', 'POST', $root, ['recipient_id' => $member])->assertCreated()->json('id');
        $messages = "$root/$conversation/messages";
        $payload = ['client_send_id' => (string) Str::uuid(), 'body' => 'Synthetic reference', 'reference' => ['type' => 'support_ticket', 'id' => $ticket]];
        $message = $this->requestFrom('manager', 'POST', $messages, $payload)->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', $messages, $payload)->assertOk()->assertJsonPath('id', $message);
        $this->requestFrom('manager', 'POST', $messages, array_diff_key($payload, ['reference' => true]))->assertConflict();
        $this->requestFrom('member', 'GET', $messages)->assertOk()->assertJsonPath('data.0.has_reference', true)->assertJsonMissingPath('data.0.reference');
        $this->requestFrom('member', 'GET', "$messages/$message/reference")->assertOk()->assertJsonPath('destination', "$tickets/$ticket");
        $this->requestFrom('admin', 'GET', "$messages/$message/reference")->assertNotFound();
        $application = ['type' => 'creative_application', 'id' => $candidate];
        $other = array_replace($payload, ['client_send_id' => (string) Str::uuid(), 'reference' => $application]);
        $this->requestFrom('member', 'POST', $messages, $other)->assertUnprocessable();
        $appMessage = $this->requestFrom('manager', 'POST', $messages, $other)->assertCreated()->json('id');
        $this->requestFrom('manager', 'GET', "$messages/$appMessage/reference")->assertOk()
            ->assertJsonPath('destination', "/api/portal/creative-approvals/$candidate");
        $this->requestFrom('member', 'GET', "$messages/$appMessage/reference")->assertNotFound();
        $this->approve('admin', $candidate, 'creative_designer')->assertOk();
        $this->requestFrom('manager', 'GET', "$messages/$appMessage/reference")->assertNotFound();
    }
}
