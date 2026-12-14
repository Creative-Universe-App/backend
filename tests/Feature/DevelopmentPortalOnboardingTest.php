<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Notifications\PortalNotificationDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DevelopmentPortalOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'synthetic-portal-password';

    private array $browsers = [];

    public function test_leadership_design_supervision_is_read_only_and_consistent(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $designer = $this->submitCreative('designer', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $dashboard = '/api/portal/dashboard/leadership';
        $list = "$dashboard/design";
        foreach (['manager', 'spv'] as $leader) {
            $this->requestFrom($leader, 'GET', $dashboard)->assertOk()->assertJsonPath('design.status', 'available')->assertJsonPath('design.total', 0);
            $this->requestFrom($leader, 'GET', $list)->assertOk()->assertJsonPath('total', 0);
        }
        $draft = DB::table('design_request_drafts')->insertGetId(['user_id' => $designer, 'create_key' => (string) Str::uuid(), 'initial_fingerprint' => str_repeat('a', 64), 'brief' => 'secret brief']);
        $id = DB::table('design_requests')->insertGetId(['draft_id' => $draft, 'designer_id' => $designer, 'category_code' => 'demo', 'status' => 'pending', 'target_date' => '2026-12-10', 'submitted_at' => now()]);
        DB::table('design_request_briefs')->insert(['design_request_id' => $id, 'version' => 1, 'author_id' => $designer, 'title' => 'Synthetic', 'brief' => 'secret brief', 'created_at' => now()]);
        $this->requestFrom('designer', 'GET', "/api/portal/odcs/design/requests/$id")->assertOk()->assertJsonPath('brief', 'secret brief');
        foreach (['video', 'photo'] as $kind) {
            $production = DB::table('production_requests')->insertGetId(['orderer_id' => $designer, 'created_by' => $designer, 'create_key' => (string) Str::uuid(), 'initial_fingerprint' => str_repeat('b', 64), 'kind' => $kind, 'status' => 'brief_review', 'created_at' => now(), 'submitted_at' => now()]);
            DB::table('production_request_briefs')->insert(['production_request_id' => $production, 'version' => 1, 'author_id' => $designer, 'details' => json_encode(['title' => 'Synthetic production']), 'created_at' => now()]);
            $this->requestFrom('manager', 'GET', "/api/portal/odcs/production/requests/$production")->assertOk();
            $this->requestFrom('spv', 'GET', "/api/portal/odcs/production/requests/$production")->assertNotFound();
        }
        $this->requestFrom('spv', 'GET', '/api/portal/odcs/production/requests')->assertOk()->assertJsonPath('total', 0);
        foreach (['manager', 'spv'] as $leader) {
            $this->requestFrom($leader, 'GET', $dashboard)->assertOk()->assertJsonPath('design.total', 1)->assertJsonPath('design.destination', $list);
            $this->requestFrom($leader, 'GET', $list)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id)
                ->assertJsonMissingPath('data.0.brief')->assertJsonMissingPath('data.0.destination')->assertDontSee('secret brief');
            $this->requestFrom($leader, 'GET', "/api/portal/odcs/design/requests/$id")->assertNotFound();
            $this->requestFrom($leader, 'GET', '/api/portal/odcs/design/requests')->assertOk()->assertJsonPath('total', 0);
            $this->assertContains($this->requestFrom($leader, 'POST', "/api/portal/odcs/design/requests/$id/acc")->status(), [403, 404]);
        }
        $this->requestFrom('designer', 'GET', $list)->assertForbidden();
        $this->requestFrom('admin', 'GET', $list)->assertForbidden();
        DB::table('user_roles')->where('user_id', $manager)->update(['role' => 'member']);
        $this->requestFrom('manager', 'GET', $list)->assertForbidden();
        $this->requestFrom('manager', 'GET', $dashboard)->assertForbidden();
        DB::listen(function ($event): void {
            if (str_contains($event->sql, 'design_requests')) {
                throw new RuntimeException('synthetic design failure');
            }
        });
        $this->requestFrom('spv', 'GET', $dashboard)->assertOk()->assertJsonPath('design.status', 'unavailable')->assertJsonPath('design.total', null)->assertDontSee('synthetic design failure');
    }

    public function test_leadership_dashboard_counts_only_current_agents_in_role_scope(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $agent = $this->submitCreative('agent', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->approve('admin', $agent, 'creative_designer')->assertOk();
        $url = '/api/portal/dashboard/leadership';
        $this->requestFrom('manager', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('leadership_dashboard', $url);
        $this->requestFrom('spv', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('leadership_dashboard', $url);
        $this->requestFrom('admin', 'GET', '/api/portal/home')->assertOk()->assertJsonMissingPath('leadership_dashboard');
        $this->requestFrom('agent', 'GET', '/api/portal/home')->assertOk()->assertJsonMissingPath('leadership_dashboard');
        $this->requestFrom('manager', 'GET', $url)->assertOk()->assertJsonPath('team.status', 'available')->assertJsonPath('team.active_agents', 1)
            ->assertJsonPath('approvals.pending', 0)->assertJsonPath('links.tickets', '/api/portal/support/tickets/summary')
            ->assertJsonPath('links.approvals', '/api/portal/creative-approvals');
        $this->requestFrom('spv', 'GET', $url)->assertOk()->assertJsonPath('team.active_agents', 1);
        $this->requestFrom('admin', 'GET', $url)->assertForbidden();
        $this->requestFrom('agent', 'GET', $url)->assertForbidden();
        DB::table('user_roles')->where('user_id', $agent)->update(['role' => 'creative_video']);
        DB::table('creative_memberships')->where('user_id', $agent)->update(['role' => 'creative_video']);
        $this->requestFrom('manager', 'GET', $url)->assertOk()->assertJsonPath('team.active_agents', 1);
        $this->requestFrom('spv', 'GET', $url)->assertOk()->assertJsonPath('team.active_agents', 0);
        DB::listen(function ($event): void {
            if (str_contains(strtolower($event->sql), 'count(') && str_contains($event->sql, 'creative_memberships')) {
                throw new RuntimeException('synthetic dashboard source failure');
            }
        });
        $this->requestFrom('spv', 'GET', $url)->assertOk()->assertJsonPath('team.status', 'unavailable')->assertJsonPath('team.active_agents', null)
            ->assertDontSee('synthetic dashboard source failure');
    }

    public function test_admin_dashboard_is_private_and_reports_independent_account_sources(): void
    {
        $this->setUpPortal();
        $this->login('admin', 'sample-admin');
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $url = '/api/portal/dashboard/admin';
        $this->requestFrom('member', 'GET', $url)->assertForbidden();
        $this->requestFrom('admin', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('admin_dashboard', $url);
        $this->requestFrom('admin', 'GET', $url)->assertOk()->assertJsonPath('accounts.status', 'available')
            ->assertJsonPath('accounts.active', 2)->assertJsonPath('approvals.pending', 0)
            ->assertJsonPath('links.tickets', '/api/portal/support/tickets/summary')
            ->assertJsonPath('links.health', '/api/portal/operations/database-health');
        DB::listen(function ($event): void {
            if (str_contains(strtolower($event->sql), 'count(') && str_contains($event->sql, 'creative_memberships')) {
                throw new RuntimeException('synthetic account count failure');
            }
        });
        $this->requestFrom('admin', 'GET', $url)->assertOk()->assertJsonPath('accounts.status', 'unavailable')
            ->assertJsonPath('accounts.active', null)->assertJsonPath('approvals.status', 'available')->assertJsonPath('approvals.pending', 0);
    }

    public function test_onboarding_accepts_reference_name_format_corrections_but_not_unrelated_names(): void
    {
        $this->setUpPortal();
        config(['app.development_doran_accounts.employee-one.name' => 'José O’Neil']);
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'GET', '/api/portal/onboarding')->assertOk()->assertJsonPath('name', 'José O’Neil');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', ['name' => 'Different Person'] + $this->profile('demo-business'))->assertUnprocessable();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', ['name' => 'josé no eil'] + $this->profile('demo-business'))->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', 'josé no eil');
    }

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

    public function test_home_resume_rechecks_ticket_access_without_changing_state(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'GET', '/api/portal/home?target_type=support_ticket&target_id=1')->assertOk()->assertJsonPath('resume.status', 'onboarding_required');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $root = '/api/portal/support/tickets';
        $ticket = $this->requestFrom('member', 'POST', $root, ['key' => (string) Str::uuid(), 'module' => 'portal', 'summary' => 'Synthetic issue', 'description' => 'Synthetic details'])->assertCreated()->json('id');
        $url = "/api/portal/home?target_type=support_ticket&target_id=$ticket";
        $this->requestFrom('member', 'GET', $url)->assertOk()->assertJsonPath('resume.status', 'available')
            ->assertJsonPath('resume.destination', "$root/$ticket")->assertJsonPath('resume.method', 'GET');
        $this->login('other', 'employee-two');
        $this->requestFrom('other', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->requestFrom('other', 'GET', $url)->assertOk()->assertJsonPath('resume.status', 'unavailable')->assertJsonMissingPath('resume.destination');
        $this->login('admin', 'sample-admin');
        $conversation = $this->requestFrom('admin', 'POST', "$root/$ticket/claim")->assertCreated()->json('conversation_id');
        $notice = DB::table('notifications')->where('type', 'support_updated')->latest('id')->value('id');
        $this->requestFrom('member', 'GET', "/api/portal/home?target_type=notification&target_id=$notice")->assertOk()
            ->assertJsonPath('resume.destination', "$root/$ticket")->assertJsonPath('resume.method', 'GET');
        $this->assertDatabaseHas('notification_recipients', ['notification_id' => $notice, 'read_at' => null]);
        $this->requestFrom('other', 'GET', "/api/portal/home?target_type=notification&target_id=$notice")->assertOk()->assertJsonPath('resume.status', 'unavailable');
        $this->requestFrom('member', 'GET', "/api/portal/home?target_type=conversation&target_id=$conversation")->assertOk()
            ->assertJsonPath('resume.destination', "/api/portal/messages/conversations/$conversation/messages");
        $this->requestFrom('admin', 'GET', "/api/portal/home?target_type=conversation&target_id=$conversation")->assertOk()->assertJsonPath('resume.status', 'available');
        $this->artisan('dev:provision-admin support-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $assignee = DB::table('auth_identities')->where('username', 'support-admin')->value('user_id');
        $this->requestFrom('admin', 'POST', "$root/$ticket/assignment", ['key' => (string) Str::uuid(), 'action' => 'handoff', 'assignee_id' => $assignee, 'reason' => 'Synthetic reassignment', 'summary' => 'Synthetic summary'])->assertOk();
        $this->requestFrom('admin', 'GET', "/api/portal/home?target_type=conversation&target_id=$conversation")->assertOk()->assertJsonPath('resume.status', 'unavailable');
        $this->requestFrom('member', 'GET', '/api/portal/home?target_type=conversation&target_id=999999')->assertOk()->assertJsonPath('resume.status', 'unavailable');
    }

    public function test_non_creative_onboarding_is_idempotent_and_rotates_the_limited_session(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'GET', '/api/portal/onboarding')->assertOk()
            ->assertJsonFragment(['code' => 'demo-business'])->assertJsonMissing(['code' => 'demo-disabled']);
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertForbidden();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-disabled'))->assertUnprocessable();
        $limited = $this->browsers['member'];
        $originalRegistryToken = DB::table('account_device_sessions')->value('token_hash');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))
            ->assertOk()->assertJsonPath('state', 'completed');
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'member');
        $this->assertNotSame($limited[config('session.cookie')], $this->browsers['member'][config('session.cookie')]);
        $this->assertNotSame($originalRegistryToken, DB::table('account_device_sessions')->value('token_hash'));
        $this->browsers['obsolete'] = $limited;
        $this->requestFrom('obsolete', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->assertDatabaseCount('user_roles', 2);
        $this->assertSame(1, DB::table('user_roles')->where('role', 'member')->count());
        $this->assertDatabaseCount('creative_approval_requests', 0);
    }

    public function test_creative_approval_enforces_reviewer_scope_slot_and_atomicity(): void
    {
        $this->setUpPortal();
        $first = $this->submitCreative('first', 'employee-one');
        $second = $this->submitCreative('second', 'employee-two');
        $third = $this->submitCreative('third', 'employee-three');
        $this->requestFrom('first', 'GET', '/api/portal/home')->assertForbidden();
        $this->requestFrom('first', 'GET', '/api/portal/creative-approvals')->assertForbidden();
        $this->requestFrom('first', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertConflict();
        $this->requestFrom('first', 'POST', '/api/portal/onboarding', $this->profile('creative'))->assertOk();
        $this->assertDatabaseCount('creative_approval_requests', 3);
        $this->login('admin', 'sample-admin');
        $this->requestFrom('admin', 'GET', '/api/portal/creative-approvals')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonMissingPath('data.0.whatsapp_number');
        $this->requestFrom('admin', 'GET', "/api/portal/creative-approvals/$first")->assertOk()
            ->assertJsonPath('application.whatsapp_number', '+12025550141');
        $contextTicket = $this->requestFrom('admin', 'POST', '/api/portal/support/tickets', ['key' => (string) Str::uuid(), 'module' => 'portal', 'summary' => 'Application issue', 'description' => 'Synthetic details', 'context_applicant_id' => $first])->assertCreated()->json('id');
        $this->requestFrom('admin', 'GET', "/api/portal/support/tickets/$contextTicket")->assertOk()->assertJsonPath('context.available', true);

        DB::unprepared("CREATE TRIGGER reject_portal_membership BEFORE INSERT ON creative_memberships BEGIN SELECT RAISE(ABORT, 'synthetic portal membership failure'); END");
        $this->approve('admin', $first, 'manager')->assertInternalServerError();
        $this->assertDatabaseHas('creative_approval_requests', ['user_id' => $first, 'status' => 'pending']);
        $this->assertDatabaseMissing('user_roles', ['user_id' => $first]);
        $this->assertDatabaseMissing('auth_audit_events', ['user_id' => $first, 'reason_code' => 'creative_approved']);
        DB::unprepared('DROP TRIGGER reject_portal_membership');

        $old = $this->browsers['first'][config('session.cookie')];
        $this->approve('admin', $first, 'manager')->assertOk();
        $this->requestFrom('admin', 'GET', "/api/portal/support/tickets/$contextTicket")->assertOk()->assertJsonPath('context.available', false);
        $this->approve('admin', $first, 'manager')->assertConflict();
        $this->requestFrom('first', 'GET', '/api/portal/onboarding')->assertOk()->assertJsonPath('destination', '/api/portal/home');
        $this->assertNotSame($old, $this->browsers['first'][config('session.cookie')]);
        $this->requestFrom('first', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'manager');
        $this->requestFrom('first', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('creative_applications.pending_count', 2);
        $this->approve('first', $second, 'spv')->assertForbidden();
        $this->approve('admin', $second, 'manager')->assertConflict();
        $this->approve('admin', $second, 'spv')->assertOk();
        $this->approve('first', $third, 'creative_designer')->assertOk();
        $this->assertDatabaseCount('creative_memberships', 3);
        $this->requestFrom('third', 'GET', '/api/portal/creative-approvals')->assertForbidden();
        DB::table('creative_memberships')->where('user_id', $first)->update(['ended_at' => now()]);
        $this->requestFrom('first', 'GET', '/api/portal/creative-approvals')->assertForbidden();
    }

    public function test_first_rejection_removes_application_and_is_visible_only_to_its_waiting_session(): void
    {
        $this->setUpPortal();
        $candidate = $this->submitCreative('candidate', 'employee-one');
        $this->login('other', 'employee-two');
        $this->login('admin', 'sample-admin');
        $decision = '/api/portal/creative-approvals/'.$candidate.'/decision';
        $this->requestFrom('admin', 'POST', $decision, ['decision' => 'rejected'])->assertNoContent();
        $this->requestFrom('admin', 'POST', $decision, ['decision' => 'rejected'])->assertNotFound();
        foreach (['users', 'auth_identities', 'onboarding_states', 'creative_approval_requests', 'account_device_sessions', 'auth_audit_events'] as $table) {
            $this->assertDatabaseMissing($table, [$table === 'users' ? 'id' : 'user_id' => $candidate]);
        }
        $this->assertDatabaseCount('portal_onboarding_rejections', 1);
        $this->requestFrom('candidate', 'GET', '/api/portal/onboarding')->assertOk()->assertExactJson(['state' => 'rejected']);
        $this->requestFrom('candidate', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('other', 'GET', '/api/portal/onboarding')->assertOk()->assertJsonPath('state', 'onboarding_required');
        $this->requestFrom('anon', 'GET', '/api/portal/onboarding')->assertUnauthorized();
        $this->login('candidate', 'employee-one');
        $user = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $this->assertNotSame($candidate, $user);
        $this->requestFrom('candidate', 'GET', '/api/portal/onboarding')->assertOk()
            ->assertJsonPath('state', 'onboarding_required')->assertJsonPath('name', null);
        $this->assertDatabaseMissing('onboarding_states', ['user_id' => $user]);
    }

    public function test_onboarding_status_poll_does_not_cache_a_superseded_waiting_state(): void
    {
        $this->setUpPortal();
        $candidate = $this->submitCreative('candidate', 'employee-one');
        $url = '/api/portal/onboarding';
        $waiting = $this->requestFrom('candidate', 'GET', $url)->assertOk()->assertJsonPath('state', 'pending');
        $this->assertTrue($waiting->headers->hasCacheControlDirective('no-store'));
        $this->login('admin', 'sample-admin');
        $this->requestFrom('admin', 'POST', "/api/portal/creative-approvals/$candidate/decision", ['decision' => 'rejected'])->assertNoContent();
        $rejected = $this->requestFrom('candidate', 'GET', $url)->assertOk()->assertExactJson(['state' => 'rejected']);
        $this->assertTrue($rejected->headers->hasCacheControlDirective('no-store'));
    }

    public function test_scheduled_suspension_revokes_sessions_and_only_verified_login_can_read_its_reason(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06 00:55:00 UTC'));
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $account = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $this->login('admin', 'sample-admin');
        $url = "/api/portal/accounts/$account/suspend";
        $this->requestFrom('admin', 'POST', $url, [])->assertUnprocessable();
        $suspend = ['reason' => 'Synthetic access review', 'end_date' => '2026-12-06'];
        $this->requestFrom('admin', 'POST', $url, $suspend)->assertNoContent();
        $this->requestFrom('admin', 'POST', $url, $suspend)->assertNoContent();
        $this->assertDatabaseCount('account_access_events', 1);
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('wrong', 'POST', '/api/portal/login', ['username' => 'employee-one', 'password' => 'incorrect'])
            ->assertUnauthorized()->assertJsonMissingPath('reason')->assertJsonMissingPath('resumes_at');

        $this->travelTo(CarbonImmutable::parse('2026-12-06 00:59:00 UTC'));
        $this->requestFrom('new', 'POST', '/api/portal/login', ['username' => 'employee-one', 'password' => self::PASSWORD])
            ->assertForbidden()->assertExactJson([
                'code' => 'account_suspended', 'reason' => 'Synthetic access review', 'resumes_at' => '2026-12-06T08:00:00+07:00',
            ]);
        $this->requestFrom('new', 'GET', '/api/portal/home')->assertUnauthorized();

        $this->travelTo(CarbonImmutable::parse('2026-12-06 01:00:00 UTC'));
        $this->login('new', 'employee-one');
        $this->requestFrom('new', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'member');
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->assertDatabaseCount('account_access_events', 2);
        $this->assertDatabaseHas('account_access_events', [
            'user_id' => $account, 'actor_id' => null, 'previous_status' => 'suspended',
            'new_status' => 'active', 'effective_at' => '2026-12-06 01:00:00',
        ]);
    }

    public function test_resign_and_reactivation_enforce_hierarchy_and_preserve_identity_and_memberships(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $agent = $this->submitCreative('agent', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->approve('admin', $agent, 'creative_designer')->assertOk();

        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => User::class, 'tokenable_id' => $agent,
            'name' => 'Synthetic token', 'token' => hash('sha256', 'synthetic-resigned-token'),
        ]);

        $this->requestFrom('manager', 'POST', "/api/portal/accounts/$manager/resign")->assertForbidden();
        $this->requestFrom('spv', 'POST', "/api/portal/accounts/$manager/resign")->assertForbidden();
        $this->requestFrom('spv', 'POST', "/api/portal/accounts/$agent/resign")->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $agent, 'tokenable_type' => User::class]);
        $this->requestFrom('spv', 'POST', "/api/portal/accounts/$agent/resign")->assertNoContent();
        $this->requestFrom('agent', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('agent-new', 'POST', '/api/portal/login', ['username' => 'employee-three', 'password' => self::PASSWORD])->assertForbidden();
        $this->assertDatabaseCount('account_admin_events', 1);
        $this->assertDatabaseHas('account_admin_events', ['action' => 'resigned', 'user_id' => $agent, 'actor_id' => $spv]);
        $this->assertSame(1, DB::table('creative_memberships')->where('user_id', $agent)->whereNotNull('ended_at')->count());

        $reactivate = "/api/portal/accounts/$agent/reactivate";
        $this->requestFrom('spv', 'POST', $reactivate, ['department_code' => 'creative', 'role' => 'manager'])->assertForbidden();
        $this->requestFrom('spv', 'POST', $reactivate, ['department_code' => 'demo-business', 'role' => 'creative_video'])->assertUnprocessable();
        $this->requestFrom('spv', 'POST', $reactivate, ['department_code' => 'creative', 'role' => 'creative_video'])->assertNoContent();
        $this->requestFrom('agent', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->travel(2)->minutes();
        $this->login('agent-new', 'employee-three');
        $this->requestFrom('agent-new', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('id', $agent)->assertJsonPath('role', 'creative_video');
        $this->assertSame(2, DB::table('creative_memberships')->where('user_id', $agent)->count());
        $this->assertDatabaseHas('creative_memberships', ['user_id' => $agent, 'role' => 'creative_video', 'ended_at' => null]);
        $this->assertDatabaseHas('account_admin_events', ['action' => 'reactivated', 'user_id' => $agent, 'actor_id' => $spv]);
    }

    public function test_creative_role_changes_obey_hierarchy_and_preserve_membership_history(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $agent = $this->submitCreative('agent', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->approve('admin', $agent, 'creative_designer')->assertOk();
        $change = "/api/portal/accounts/$agent/transfer";
        $input = ['department_code' => 'creative', 'role' => 'creative_video', 'reason' => 'Synthetic role change'];
        $this->requestFrom('agent', 'POST', $change, $input)->assertForbidden();
        $this->requestFrom('spv', 'POST', $change, ['role' => 'manager'] + $input)->assertForbidden();
        $this->requestFrom('admin', 'POST', $change, ['role' => 'spv'] + $input)->assertConflict();
        $this->requestFrom('spv', 'POST', $change, $input)->assertNoContent();
        $this->requestFrom('spv', 'POST', $change, $input)->assertNoContent();
        $this->requestFrom('agent', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'creative_video');
        $this->assertSame(1, DB::table('creative_memberships')->where('user_id', $agent)->where('role', 'creative_designer')->whereNotNull('ended_at')->count());
        $this->assertDatabaseHas('creative_memberships', ['user_id' => $agent, 'role' => 'creative_video', 'ended_at' => null]);
        $this->assertSame(1, DB::table('account_admin_events')->where('user_id', $agent)->where('action', 'department_transferred')->count());
    }

    public function test_department_transfers_change_live_access_and_end_hrd_grants_without_a_second_onboarding(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-two');
        $spv = $this->submitCreative('spv', 'employee-three');
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $member = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $this->requestFrom('spv', 'GET', '/api/portal/home')->assertOk()
            ->assertJsonPath('modules.design.destination', '/api/portal/odcs/design/requests')
            ->assertJsonMissingPath('modules.production_requests');
        $this->requestFrom('spv', 'GET', '/api/portal/forms/drafts')->assertOk();

        $this->requestFrom('member', 'PATCH', '/api/portal/account/department', ['department_code' => 'creative'])->assertUnprocessable();
        $this->requestFrom('member', 'GET', '/api/portal/account/departments')->assertOk()
            ->assertJsonCount(2, 'departments')->assertJsonMissing(['code' => 'creative'])->assertJsonMissing(['code' => 'demo-disabled']);
        $this->requestFrom('member', 'PATCH', '/api/portal/account/department', ['department_code' => 'demo-other'])->assertNoContent();
        $home = $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'member');
        $home->assertJsonPath('permissions', []);
        $home->assertJsonPath('modules.design.destination', '/api/portal/odcs/design/requests')
            ->assertJsonMissingPath('modules.creative_space');
        $this->requestFrom('member', 'GET', '/api/portal/creative-space/directory')->assertForbidden();
        $grant = "/api/portal/accounts/$member/assessment-hrd";
        $this->requestFrom('manager', 'PUT', $grant, ['granted' => true])->assertForbidden();
        $this->requestFrom('admin', 'PUT', $grant, ['granted' => true])->assertNoContent();
        $this->requestFrom('admin', 'PUT', $grant, ['granted' => true])->assertNoContent();
        $this->assertDatabaseCount('user_permissions', 1);
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('permissions', ['assessment.hrd']);

        $transfer = "/api/portal/accounts/$member/transfer";
        $this->requestFrom('manager', 'POST', $transfer, ['department_code' => 'creative', 'role' => 'spv', 'reason' => 'Synthetic transfer'])
            ->assertForbidden();
        $this->requestFrom('manager', 'POST', $transfer, ['department_code' => 'creative', 'role' => 'creative_designer', 'reason' => 'Synthetic transfer'])
            ->assertNoContent();
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('id', $member)
            ->assertJsonPath('role', 'creative_designer')->assertJsonPath('permissions', [])
            ->assertJsonPath('modules.creative_space.destination', '/api/portal/creative-space/directory')
            ->assertJsonMissingPath('modules.production_requests')->assertJsonMissingPath('modules.forms');
        $this->requestFrom('member', 'GET', '/api/portal/creative-space/directory')->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/forms/drafts')->assertForbidden();
        $this->requestFrom('manager', 'GET', '/api/portal/home')->assertOk()
            ->assertJsonPath('modules.forms.destination', '/api/portal/forms/drafts')
            ->assertJsonPath('modules.retail_branding.destination', '/api/portal/retail/stores')
            ->assertJsonPath('modules.retail_kv.destination', '/api/portal/retail/tasks');
        $this->assertSame(1, DB::table('user_permissions')->where('user_id', $member)->whereNotNull('ended_at')->count());
        $this->assertDatabaseMissing('creative_approval_requests', ['user_id' => $member]);
        $this->requestFrom('admin', 'PUT', $grant, ['granted' => true])->assertConflict();
        $this->requestFrom('member', 'PATCH', '/api/portal/account/department', ['department_code' => 'demo-business'])->assertForbidden();
        $this->requestFrom('member', 'GET', '/api/portal/account/departments')->assertForbidden();

        $this->requestFrom('manager', 'POST', $transfer, ['department_code' => 'demo-business', 'reason' => 'Synthetic return'])->assertNoContent();
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('id', $member)
            ->assertJsonPath('role', 'member')->assertJsonPath('permissions', [])
            ->assertJsonMissingPath('modules.creative_space')->assertJsonPath('modules.production_requests.destination', '/api/portal/odcs/production/requests');
        $this->requestFrom('member', 'GET', '/api/portal/creative-space/directory')->assertForbidden();
        $this->assertSame(1, DB::table('creative_memberships')->where('user_id', $member)->whereNotNull('ended_at')->count());
        $this->assertSame(3, DB::table('account_admin_events')->where('user_id', $member)->where('action', 'department_transferred')->count());
    }

    public function test_account_directory_and_detail_follow_management_hierarchy(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $agent = $this->submitCreative('agent', 'employee-two');
        $this->login('member', 'employee-three');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $member = DB::table('auth_identities')->where('username', 'employee-three')->value('user_id');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $agent, 'creative_designer')->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/accounts')->assertForbidden();
        $this->requestFrom('admin', 'GET', '/api/portal/accounts')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonMissingPath('data.0.whatsapp_number')->assertJsonMissingPath('data.0.email');
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?q=employee-three')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $member);
        $this->requestFrom('manager', 'GET', '/api/portal/accounts')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $agent);
        $this->requestFrom('manager', 'GET', "/api/portal/accounts/$member")->assertForbidden();
        $this->requestFrom('manager', 'GET', "/api/portal/accounts/$agent")->assertOk()
            ->assertJsonPath('account.whatsapp_number', '+12025550141')->assertHeader('Cache-Control', 'no-store, private');
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?role=member&department_code=demo-business&access_status=active')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $member);
        $this->requestFrom('manager', 'GET', '/api/portal/accounts?role=member')->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?access_status=unknown')->assertUnprocessable();
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$agent/suspend", ['reason' => 'Synthetic suspension'])->assertNoContent();
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?access_status=suspended')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $agent);
        DB::table('portal_account_restrictions')->where('user_id', $agent)->update(['resumes_at' => now()->subMinute()]);
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?access_status=suspended')->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?role=creative_designer&access_status=active')->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$agent/resign")->assertNoContent();
        $this->requestFrom('admin', 'GET', '/api/portal/accounts?access_status=resigned')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $agent);
        $this->requestFrom('admin', 'GET', "/api/portal/accounts/$agent")->assertOk()->assertJsonPath('restriction.status', 'resigned');
        $this->requestFrom('manager', 'GET', "/api/portal/accounts/$member/history")->assertForbidden();
        $this->requestFrom('manager', 'GET', "/api/portal/accounts/$agent/history")->assertOk()
            ->assertJsonPath('administration.data.0.action', 'resigned')->assertJsonPath('administration.data.0.changes.previous_role', 'creative_designer')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->requestFrom('admin', 'GET', '/api/portal/accounts')->assertOk()->assertJsonPath('total', 3);
    }

    public function test_admin_can_revoke_another_account_sessions_with_reason(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('member-second', 'employee-one');
        $member = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $manager = $this->submitCreative('manager', 'employee-two');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $endpoint = "/api/portal/accounts/$member/revoke-sessions";
        $input = ['reason' => 'Synthetic security review'];
        $this->requestFrom('manager', 'POST', $endpoint, $input)->assertForbidden();
        $this->requestFrom('admin', 'POST', $endpoint, [])->assertUnprocessable();
        $this->requestFrom('admin', 'POST', $endpoint, $input)->assertNoContent();
        $this->requestFrom('admin', 'POST', $endpoint, $input)->assertNoContent();
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('member-second', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('manager', 'GET', '/api/portal/home')->assertOk();
        $event = DB::table('account_admin_events')->where('user_id', $member)->where('action', 'sessions_revoked')->sole();
        $this->assertSame($input['reason'], $event->reason);
        $this->assertSame(2, json_decode($event->changes, true)['devices_revoked']);
        $this->login('member-new', 'employee-one');
        $this->requestFrom('member-new', 'GET', '/api/portal/home')->assertOk();
    }

    public function test_admin_can_correct_non_creative_member_name_with_audited_reason(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $member = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $manager = $this->submitCreative('manager', 'employee-two');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $endpoint = "/api/portal/accounts/$member/name";
        $input = ['name' => 'Official New Name', 'reason' => 'Official name correction'];
        $this->requestFrom('member', 'PATCH', $endpoint, $input)->assertForbidden();
        $this->requestFrom('manager', 'PATCH', $endpoint, $input)->assertForbidden();
        $this->requestFrom('admin', 'PATCH', $endpoint, ['name' => $input['name']])->assertUnprocessable();
        $this->requestFrom('admin', 'PATCH', "/api/portal/accounts/$manager/name", $input)->assertConflict();
        $this->requestFrom('admin', 'PATCH', $endpoint, $input)->assertNoContent();
        $this->requestFrom('admin', 'PATCH', $endpoint, $input)->assertNoContent();
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', $input['name']);
        $event = DB::table('account_admin_events')->where('user_id', $member)->where('action', 'member_name_corrected')->sole();
        $this->assertSame('Official name correction', $event->reason);
        $this->assertSame(['name' => ['before' => 'Synthetic Employee', 'after' => $input['name']]], json_decode($event->changes, true));
        $this->requestFrom('admin', 'GET', "/api/portal/accounts/$member/history")->assertOk()
            ->assertJsonPath('administration.data.0.changes.name.after', $input['name'])
            ->assertJsonPath('administration.data.0.reason', $input['reason']);
    }

    public function test_admin_can_reset_another_local_admin_password(): void
    {
        $this->setUpPortal();
        config(['app.development_password_change' => true]);
        $this->artisan('dev:provision-admin second-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->login('admin', 'sample-admin');
        $this->login('second', 'second-admin');
        $id = DB::table('auth_identities')->where('username', 'second-admin')->value('user_id');
        $this->requestFrom('admin', 'GET', '/api/portal/local-admins?q=second-admin')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id)->assertJsonMissingPath('data.0.password_hash');
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/local-admins')->assertForbidden();
        $input = ['new_password' => 'replacement-synthetic-password', 'reason' => 'Synthetic recovery'];
        $this->requestFrom('second', 'POST', "/api/portal/accounts/$id/reset-admin-password", $input)->assertForbidden();
        $oldHash = DB::table('auth_identities')->where('user_id', $id)->value('password_hash');
        DB::unprepared("CREATE TRIGGER reject_admin_reset BEFORE INSERT ON account_admin_events WHEN NEW.action = 'local_password_reset' BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$id/reset-admin-password", $input)->assertInternalServerError();
        $this->assertSame($oldHash, DB::table('auth_identities')->where('user_id', $id)->value('password_hash'));
        $this->requestFrom('second', 'GET', '/api/portal/home')->assertOk();
        $this->assertDatabaseMissing('auth_audit_events', ['user_id' => $id, 'reason_code' => 'dev_password_reset']);
        DB::unprepared('DROP TRIGGER reject_admin_reset');
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$id/reset-admin-password", $input)->assertNoContent();
        $this->requestFrom('second', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('new', 'POST', '/api/portal/login', ['username' => 'second-admin', 'password' => $input['new_password']])->assertOk();
        $this->assertDatabaseHas('account_admin_events', ['user_id' => $id, 'action' => 'local_password_reset', 'reason' => $input['reason']]);
        $this->requestFrom('admin', 'GET', "/api/portal/accounts/$id/history")->assertOk()
            ->assertJsonPath('administration.data.0.action', 'local_password_reset')
            ->assertJsonPath('administration.data.0.reason', $input['reason'])
            ->assertJsonMissingPath('administration.data.0.password_hash');
        $this->requestFrom('member', 'GET', "/api/portal/accounts/$id/history")->assertForbidden();
        $this->requestFrom('admin', 'GET', "/api/portal/operations/activity?target_id=$id&action=local_password_reset")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.target_id', $id)->assertJsonMissingPath('data.0.password_hash');
        $this->requestFrom('member', 'GET', '/api/portal/operations/activity')->assertForbidden();
        Storage::fake('local');
        $this->requestFrom('admin', 'GET', '/api/portal/operations/database-health')->assertOk()->assertJsonPath('database.status', 'not_checked');
        $this->requestFrom('admin', 'POST', '/api/portal/operations/database-health')->assertOk()->assertJsonPath('database.status', 'healthy');
        $this->requestFrom('admin', 'GET', '/api/portal/operations/database-health')->assertOk()->assertJsonPath('database.status', 'healthy')->assertJsonPath('doran.status', 'not_checked');
        $this->requestFrom('member', 'POST', '/api/portal/operations/database-health')->assertForbidden();
        $this->artisan('portal:check-database')->expectsOutput('Database status: healthy.')->assertSuccessful();
        config(['app.development_portal' => false]);
        $this->artisan('portal:check-database')->assertFailed();
        config(['app.development_portal' => true]);
        $this->requestFrom('admin', 'GET', "/api/portal/operations/activity?source=authentication&target_id=$id&action=dev_password_reset")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.source', 'authentication')->assertJsonPath('data.0.actor_id', null);
    }

    public function test_portal_admin_can_change_local_password_and_revoke_sessions(): void
    {
        $this->setUpPortal();
        config(['app.development_password_change' => true]);
        $this->login('admin', 'sample-admin');
        $this->login('admin-second', 'sample-admin');
        $this->requestFrom('admin', 'PATCH', '/api/portal/account', ['name' => 'Development Operator'])->assertOk()->assertJsonPath('name', 'Development Operator');
        $this->requestFrom('admin-second', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', 'Development Operator');
        $this->requestFrom('admin', 'PATCH', '/api/portal/account', ['name' => 'Changed', 'role' => 'member'])->assertUnprocessable();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $endpoint = '/api/portal/account/password';
        $input = ['current_password' => self::PASSWORD, 'new_password' => 'new-synthetic-password'];
        $this->requestFrom('member', 'POST', $endpoint, $input)->assertForbidden();
        config(['app.development_password_change' => false]);
        $this->requestFrom('admin', 'POST', $endpoint, $input)->assertNotFound();
        config(['app.development_password_change' => true]);
        $this->requestFrom('admin', 'POST', $endpoint, ['current_password' => 'incorrect'] + $input)->assertUnprocessable();
        $this->requestFrom('admin', 'POST', $endpoint, $input)->assertNoContent();
        $this->requestFrom('admin-second', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('admin', 'GET', '/api/portal/home')->assertUnauthorized();
        $this->requestFrom('admin-new', 'POST', '/api/portal/login', ['username' => 'sample-admin', 'password' => self::PASSWORD])->assertUnauthorized();
        $this->requestFrom('admin-new', 'POST', '/api/portal/login', ['username' => 'sample-admin', 'password' => $input['new_password']])->assertOk();
        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk();
        $this->assertDatabaseHas('auth_audit_events', ['reason_code' => 'dev_password_changed']);
    }

    public function test_account_settings_follow_the_current_session_and_share_preferences_across_devices(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertForbidden();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('member-second', 'employee-one');
        $this->login('other', 'employee-two');
        $this->requestFrom('other', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $foreign = $this->requestFrom('other', 'GET', '/api/portal/account/devices')->assertOk()->json('current_device_id');

        $this->requestFrom('member', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('account', '/api/portal/account');
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('username', 'employee-one')
            ->assertJsonMissingPath('password_hash');
        $this->requestFrom('member', 'PATCH', '/api/portal/account', ['name' => 'Synthetic Renamed', 'username' => 'fake'])->assertUnprocessable();
        $this->requestFrom('member', 'PATCH', '/api/portal/account', ['name' => 'Synthetic Renamed'])->assertUnprocessable();
        $this->requestFrom('member', 'PATCH', '/api/portal/account', ['name' => 'synthetic  employee'])
            ->assertOk()->assertJsonPath('name', 'synthetic  employee');
        $this->requestFrom('member-second', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', 'synthetic  employee');
        $this->requestFrom('other', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('name', 'Synthetic Employee');
        $preferences = '/api/portal/account/preferences';
        $this->requestFrom('member', 'GET', $preferences)->assertOk()->assertExactJson(['theme' => 'auto', 'language_code' => 'id']);
        $this->requestFrom('member', 'PUT', $preferences, ['theme' => 'dark'])->assertOk();
        $this->requestFrom('member-second', 'GET', $preferences)->assertOk()->assertExactJson(['theme' => 'dark', 'language_code' => 'id']);
        $this->requestFrom('member-second', 'PUT', $preferences, ['theme' => 'invalid'])->assertUnprocessable();
        $this->requestFrom('other', 'GET', $preferences)->assertOk()->assertJsonPath('theme', 'auto');
        $this->assertDatabaseCount('user_preferences', 1);

        $devices = '/api/portal/account/devices';
        $current = $this->requestFrom('member', 'GET', $devices)->assertOk()->assertJsonCount(2, 'devices')->json('current_device_id');
        $second = $this->requestFrom('member-second', 'GET', $devices)->assertOk()->json('current_device_id');
        $this->requestFrom('member', 'DELETE', "$devices/$current")->assertConflict();
        $this->requestFrom('member', 'DELETE', "$devices/$foreign")->assertNotFound();
        $this->requestFrom('member', 'DELETE', "$devices/$second")->assertNoContent();
        $this->requestFrom('member-second', 'PUT', $preferences, ['theme' => 'light'])->assertUnauthorized();
        $this->requestFrom('member', 'GET', '/api/portal/account/history')
            ->assertOk()->assertJsonFragment(['reason_code' => 'portal_device_revoked']);
        $this->requestFrom('member', 'POST', '/api/portal/account/logout-all', ['confirm' => false])->assertUnprocessable();
        $memberId = DB::table('auth_identities')->where('username', 'employee-one')->value('user_id');
        $otherId = DB::table('auth_identities')->where('username', 'employee-two')->value('user_id');
        foreach ([$memberId, $otherId] as $id) {
            DB::table('personal_access_tokens')->insert([
                'tokenable_type' => User::class, 'tokenable_id' => $id,
                'name' => 'Synthetic token', 'token' => hash('sha256', 'synthetic-'.$id),
            ]);
        }
        $this->requestFrom('member', 'POST', '/api/portal/account/logout-all', ['confirm' => true])->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $memberId, 'tokenable_type' => User::class]);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $otherId, 'tokenable_type' => User::class]);
        $this->requestFrom('member', 'GET', $preferences)->assertUnauthorized();
        $this->requestFrom('other', 'GET', $preferences)->assertOk();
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
        $this->requestFrom('public', 'POST', $intake, $input + ['password' => 'synthetic-do-not-store'])->assertUnprocessable();
        $reference = $this->requestFrom('public', 'POST', $intake, $input)->assertCreated()->assertJsonMissingPath('email')->json('reference');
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

    public function test_notification_recipients_keep_independent_read_state_and_current_destinations(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();
        $inbox = '/api/portal/notifications';
        $spvApproval = $this->requestFrom('spv', 'GET', $inbox)->assertOk()->assertJsonPath('unread_count', 1)
            ->assertJsonPath('notifications.data.0.type', 'creative_application_approved')->json('notifications.data.0.id');
        $this->requestFrom('manager', 'POST', "$inbox/$spvApproval/read")->assertNotFound();

        $candidate = $this->submitCreative('candidate', 'employee-three');
        $notice = DB::table('notifications')->where('type', 'creative_application_submitted')->value('id');
        $this->requestFrom('candidate', 'POST', '/api/portal/onboarding', $this->profile('creative'))->assertOk();
        $this->requestFrom('candidate', 'GET', $inbox)->assertForbidden();
        $this->assertSame(2, DB::table('notification_recipients')->where('notification_id', $notice)->count());
        $managerInbox = $this->requestFrom('manager', 'GET', "$inbox?unread=1")->assertOk()->assertJsonPath('unread_count', 2);
        $managerInbox->assertJsonPath('notifications.data.0.id', $notice)->assertJsonMissingPath('notifications.data.0.target');
        $this->requestFrom('manager', 'POST', "$inbox/$notice/open")->assertOk()->assertJsonPath('destination', '/api/portal/creative-approvals');
        $this->requestFrom('manager', 'POST', "$inbox/$notice/read")->assertNoContent();
        $this->requestFrom('manager', 'GET', "$inbox?unread=1")->assertOk()
            ->assertJsonPath('unread_count', 1)->assertJsonPath('notifications.total', 1);
        $this->requestFrom('spv', 'GET', $inbox)->assertOk()->assertJsonPath('unread_count', 2);
        $this->requestFrom('manager', 'POST', "$inbox/read-all")->assertNoContent();
        $this->requestFrom('manager', 'GET', $inbox)->assertOk()->assertJsonPath('unread_count', 0);
        $this->requestFrom('spv', 'GET', $inbox)->assertOk()->assertJsonPath('unread_count', 2);

        $this->approve('manager', $candidate, 'creative_designer')->assertOk();
        $approved = $this->requestFrom('candidate', 'GET', $inbox)->assertOk()
            ->assertJsonPath('unread_count', 1)->assertJsonPath('notifications.data.0.type', 'creative_application_approved')->json('notifications.data.0.id');
        $this->requestFrom('candidate', 'POST', "$inbox/$approved/open")->assertOk()->assertJsonPath('destination', '/api/portal/home');
    }

    public function test_private_pusher_signature_and_retry_use_one_persisted_notification(): void
    {
        $this->setUpPortal();
        $member = $this->submitCreative('candidate', 'employee-one');
        $this->login('admin', 'sample-admin');
        $url = '/api/portal/notifications/broadcast-auth';
        $channel = "private-portal.users.$member";
        $socket = ['channel_name' => $channel, 'socket_id' => '123.456'];
        $this->requestFrom('candidate', 'POST', $url, $socket)->assertForbidden();
        $this->approve('admin', $member, 'creative_designer')->assertOk();
        $this->requestFrom('candidate', 'POST', $url, $socket)->assertServiceUnavailable();
        $this->artisan('portal:deliver-notification-signals')->assertFailed();
        $this->assertDatabaseCount('notification_broadcast_deliveries', 1);

        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'synthetic-pusher-key',
            'broadcasting.connections.pusher.secret' => 'synthetic-pusher-secret',
            'broadcasting.connections.pusher.app_id' => '12345',
            'broadcasting.connections.pusher.options.cluster' => 'mt1',
            'broadcasting.connections.pusher.options.useTLS' => true,
        ]);
        $expected = 'synthetic-pusher-key:'.hash_hmac('sha256', "123.456:$channel", 'synthetic-pusher-secret');
        $this->requestFrom('admin', 'POST', $url, $socket)->assertForbidden();
        $this->requestFrom('candidate', 'POST', $url, $socket)->assertOk()->assertExactJson(['auth' => $expected]);
        $this->requestFrom('candidate', 'POST', $url, array_replace($socket, ['socket_id' => 'invalid']))->assertUnprocessable();

        $id = DB::table('notifications')->value('id');
        $transport = Mockery::mock();
        $transport->shouldReceive('broadcast')->once()->with([$channel], 'portal.notifications.changed', ['notification_id' => $id])
            ->ordered()->andThrow(new RuntimeException('synthetic Pusher transport failure'));
        $transport->shouldReceive('broadcast')->once()->with([$channel], 'portal.notifications.changed', ['notification_id' => $id])
            ->ordered();
        Broadcast::shouldReceive('connection')->with('pusher')->andReturn($transport);
        DB::table('notification_broadcast_deliveries')->update([
            'lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->subMinute(),
        ]);

        $delivery = app(PortalNotificationDelivery::class);
        $this->assertSame(['sent' => 0, 'failed' => 1], $delivery->drain(50));
        $this->assertDatabaseHas('notification_broadcast_deliveries', ['notification_id' => $id, 'attempts' => 1, 'delivered_at' => null]);
        $this->assertSame(['sent' => 0, 'failed' => 0], $delivery->drain(50));
        $this->requestFrom('candidate', 'GET', '/api/portal/notifications')->assertOk()->assertJsonPath('unread_count', 1);
        $this->travel(1)->minute();
        $this->assertSame(['sent' => 1, 'failed' => 0], $delivery->drain(50));
        $this->assertSame(['sent' => 0, 'failed' => 0], $delivery->drain(50));
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('notification_recipients', 1);
        $this->assertDatabaseHas('notification_broadcast_deliveries', ['notification_id' => $id, 'attempts' => 2]);
        $this->assertNotNull(DB::table('notification_broadcast_deliveries')->value('delivered_at'));
        $this->requestFrom('candidate', 'POST', '/api/portal/logout')->assertNoContent();
        $this->requestFrom('candidate', 'POST', $url, $socket)->assertUnauthorized();
    }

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

    public function test_design_drafts_are_private_versioned_and_preserve_unconfigured_selections(): void
    {
        $this->setUpPortal();
        $url = '/api/portal/odcs/design/drafts';
        $this->login('owner', 'employee-one');
        $this->requestFrom('owner', 'GET', $url)->assertForbidden();
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('outside', 'employee-two');
        $this->requestFrom('outside', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $payload = ['key' => (string) Str::uuid(), 'stage' => 'brief', 'category_code' => 'demo-social', 'designer_id' => 999];
        $draft = $this->requestFrom('owner', 'POST', $url, $payload)->assertCreated()->assertJsonPath('state', 'draft')
            ->assertJsonPath('selection_status.category', 'catalog_unconfigured')->assertJsonPath('selection_status.designer', 'unavailable')
            ->assertJsonPath('revision', 1)->json('id');
        $this->requestFrom('owner', 'POST', $url, $payload)->assertOk()->assertJsonPath('id', $draft);
        $this->requestFrom('owner', 'POST', $url, array_replace($payload, ['stage' => 'review']))->assertConflict();
        $this->requestFrom('outside', 'GET', "$url/$draft")->assertNotFound();
        $this->requestFrom('outside', 'PATCH', "$url/$draft", ['revision' => 1, 'brief' => 'Synthetic foreign edit'])->assertNotFound();
        $this->requestFrom('owner', 'PATCH', "$url/$draft", ['revision' => 1, 'reference_links' => ['ftp://example.invalid/reference']])->assertUnprocessable();
        $this->requestFrom('owner', 'PATCH', "$url/$draft", [
            'revision' => 1, 'stage' => 'review', 'brief' => 'Synthetic preserved brief', 'reference_links' => ['https://example.invalid/reference'],
            'mode' => 'manual', 'requested_date' => '2026-12-20',
        ])->assertOk()->assertJsonPath('revision', 2)->assertJsonPath('category_code', 'demo-social');
        $this->requestFrom('owner', 'PATCH', "$url/$draft", ['revision' => 1, 'brief' => 'Synthetic stale edit'])->assertConflict();
        $this->requestFrom('owner', 'POST', '/api/portal/logout')->assertNoContent();
        $this->login('owner-reconnected', 'employee-one');
        $this->requestFrom('owner-reconnected', 'GET', "$url/$draft")->assertOk()->assertJsonPath('brief', 'Synthetic preserved brief')
            ->assertJsonPath('reference_links.0', 'https://example.invalid/reference')->assertJsonPath('requested_date', '2026-12-20');
        $this->requestFrom('outside', 'GET', $url)->assertOk()->assertJsonPath('total', 0);
        $this->assertDatabaseCount('design_request_drafts', 1);
        $this->assertDatabaseCount('fixture_design_requests', 0);
        $this->assertDatabaseCount('fixture_design_allocations', 0);
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_special_design_work_requires_a_grant_or_leader_and_keeps_milestone_history(): void
    {
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_external_categories' => ['souvenir']]);
        $url = '/api/portal/odcs/design/special';
        $external = ['key' => (string) Str::uuid(), 'kind' => 'external', 'title' => 'Synthetic external', 'brief' => 'Synthetic brief', 'category' => 'souvenir'];
        $this->requestFrom('designer', 'POST', $url, $external)->assertForbidden();
        $grant = "$url/external-categories/souvenir/$designer";
        $this->requestFrom('designer', 'PUT', $grant)->assertForbidden();
        $this->requestFrom('spv', 'PUT', $grant)->assertNoContent();
        $externalId = $this->requestFrom('designer', 'POST', $url, $external)->assertCreated()->json('id');
        $this->requestFrom('designer', 'POST', $url, $external)->assertOk()->assertJsonPath('id', $externalId);
        $this->requestFrom('owner', 'GET', "$url/$externalId")->assertNotFound();
        $this->requestFrom('designer', 'POST', "$url/$externalId/client-acc")->assertNoContent();
        $this->requestFrom('spv', 'DELETE', $grant)->assertNoContent();
        $this->requestFrom('designer', 'POST', $url, ['key' => (string) Str::uuid()] + $external)->assertForbidden();

        $big = ['key' => (string) Str::uuid(), 'kind' => 'big_project', 'title' => 'Synthetic project', 'brief' => 'Synthetic CEO direction'];
        $this->requestFrom('designer', 'POST', $url, $big)->assertForbidden();
        $project = $this->requestFrom('spv', 'POST', $url, $big)->assertCreated()->json('id');
        $this->requestFrom('designer', 'GET', "$url/$project")->assertNotFound();
        $milestones = "$url/$project/milestones";
        $first = ['title' => 'Concept', 'target' => '2026-12-18', 'designer_id' => $designer];
        $milestone = $this->requestFrom('spv', 'POST', $milestones, $first)->assertCreated()->json('id');
        $this->requestFrom('designer', 'GET', "$url/$project")->assertOk()->assertJsonPath('milestones.0.revision', 1);
        $changed = ['target' => '2026-12-19', 'revision' => 1, 'reason' => 'Synthetic clarification'] + $first;
        $this->requestFrom('spv', 'PUT', "$milestones/$milestone", $changed)->assertOk()->assertJsonPath('revision', 2);
        $this->requestFrom('spv', 'PUT', "$milestones/$milestone", $changed)->assertConflict();
        $this->requestFrom('spv', 'GET', "$url/$project")->assertOk()->assertJsonPath('milestones.0.history.0.target', '2026-12-18');
        $this->assertDatabaseCount('design_request_allocations', 0);
    }

    public function test_big_project_confirmation_consumes_shared_capacity_and_closure_requires_recorded_acc(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => ['holidays' => [], 'categories' => [
            'demo' => ['quadrant' => 2, 'minutes' => 300, 'revisions' => 1, 'designers' => [$designer]],
        ]]]);
        $root = '/api/portal/odcs/design';
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", ['key' => (string) Str::uuid(), 'designer_id' => $designer,
            'category_code' => 'demo', 'title' => 'Regular request', 'brief' => 'Synthetic', 'mode' => 'auto'])->assertCreated()->json('id');
        $estimate = "$root/drafts/$draft/estimate";
        $start = $this->requestFrom('owner', 'GET', $estimate)->assertOk()->json('earliest_date');
        $project = $this->requestFrom('spv', 'POST', "$root/special", ['key' => (string) Str::uuid(), 'kind' => 'big_project',
            'title' => 'Synthetic', 'brief' => 'Synthetic', 'requires_ceo_acc' => true])->assertCreated()->json('id');
        $url = "$root/special/$project";
        $milestone = $this->requestFrom('spv', 'POST', "$url/milestones", ['title' => 'Concept', 'designer_id' => $designer, 'target' => '2026-12-08'])->assertCreated()->json('id');
        $item = "$url/milestones/$milestone";
        $this->requestFrom('designer', 'POST', "$item/estimate", ['revision' => 1, 'minutes' => 360])->assertOk();
        $this->requestFrom('owner', 'GET', $estimate)->assertOk()->assertJsonPath('earliest_date', $start);
        $this->requestFrom('designer', 'POST', "$item/confirm", ['revision' => 2])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$item/confirm", ['revision' => 2])->assertOk();
        $this->requestFrom('owner', 'GET', $estimate)->assertOk()->assertJsonPath('earliest_date', '2026-12-08');
        $final = ['handoff_reference' => 'Synthetic softfile receipt'];
        $this->requestFrom('spv', 'POST', "$url/close", $final)->assertConflict();
        $this->requestFrom('spv', 'POST', "$url/ceo-decision", ['decision' => 'approved', 'reference' => 'Synthetic interim review'])->assertConflict();
        $this->requestFrom('spv', 'POST', "$item/finish", ['revision' => 3])->assertOk();
        $this->requestFrom('spv', 'POST', "$url/close", $final)->assertConflict();
        $this->requestFrom('designer', 'POST', "$url/ceo-decision", ['decision' => 'approved', 'reference' => 'Synthetic record'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$url/ceo-decision", ['decision' => 'approved', 'reference' => 'Synthetic record'])->assertNoContent();
        $this->requestFrom('spv', 'POST', "$url/close", $final)->assertNoContent();
        $this->requestFrom('spv', 'POST', "$url/close", $final)->assertNoContent();
        $this->requestFrom('spv', 'GET', $url)->assertOk()->assertJsonPath('status', 'completed');
        $this->requestFrom('spv', 'PUT', $item, ['revision' => 4, 'title' => 'Late change', 'reason' => 'Synthetic'])->assertConflict();
    }

    public function test_urgent_moves_only_after_leader_decision_within_same_quadrant(): void
    {
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => ['holidays' => [], 'categories' => [
            'urgent-demo' => ['quadrant' => 2, 'minutes' => 30, 'revisions' => 1, 'designers' => [$designer]],
        ]]]);
        $root = '/api/portal/odcs/design';
        foreach ([1, 2] as $item) {
            $draft = $this->requestFrom('owner', 'POST', "$root/drafts", ['key' => (string) Str::uuid(), 'designer_id' => $designer,
                'category_code' => 'urgent-demo', 'title' => "Synthetic $item", 'brief' => 'Synthetic brief', 'mode' => 'auto'])->assertCreated()->json('id');
            $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
            $this->requestFrom('designer', 'POST', "$root/requests/$id/acc")->assertOk();
        }
        $task = "$root/requests/$id";
        $url = "$task/urgent";
        $this->requestFrom('owner', 'POST', $url, ['reason' => 'Synthetic urgency'])->assertCreated();
        $this->requestFrom('designer', 'POST', "$task/start")->assertConflict();
        $decision = ['decision' => 'move', 'position' => 1, 'reason' => 'Synthetic reviewed impact'];
        $this->requestFrom('owner', 'POST', "$url/decision", $decision)->assertForbidden();
        $this->requestFrom('spv', 'POST', "$url/decision", $decision)->assertOk()->assertJsonCount(1, 'affected');
        $this->requestFrom('spv', 'POST', "$url/decision", $decision)->assertOk();
        $this->requestFrom('designer', 'POST', "$task/start")->assertOk();
    }

    public function test_design_reassignment_preserves_snapshot_and_revokes_previous_participant(): void
    {
        $designer = $this->setUpDesignReviewTeam();
        $replacement = DB::table('auth_identities')->where('username', 'employee-two')->value('user_id');
        $root = '/api/portal/odcs/design';
        config(['app.development_design_calendar' => ['holidays' => [], 'categories' => [
            'demo' => ['quadrant' => 2, 'minutes' => 90, 'revisions' => 1, 'designers' => [$designer, $replacement]],
        ]]]);
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", ['key' => (string) Str::uuid(), 'designer_id' => $designer,
            'category_code' => 'demo', 'title' => 'Synthetic', 'brief' => 'Synthetic brief', 'mode' => 'auto'])->assertCreated()->json('id');
        $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
        $task = "$root/requests/$id";
        $conversation = $this->requestFrom('designer', 'POST', "$task/acc")->assertOk()->json('conversation_id');
        $this->requestFrom('designer', 'POST', "$task/start")->assertOk();
        $change = ['key' => (string) Str::uuid(), 'expected_designer' => $designer, 'designer_id' => $replacement, 'reason' => 'leave'];
        $this->requestFrom('owner', 'POST', "$task/reassign", $change)->assertForbidden();
        $this->requestFrom('spv', 'POST', "$task/reassign", $change)->assertOk()->assertJsonPath('designer_id', $replacement);
        $this->requestFrom('spv', 'POST', "$task/reassign", $change)->assertOk();
        $this->assertDatabaseCount('design_reassignments', 1);
        $this->assertDatabaseHas('design_requests', ['id' => $id, 'designer_id' => $replacement, 'status' => 'queued', 'accepted_minutes' => 90, 'first_started_at' => null]);
        $this->assertDatabaseHas('design_work_sessions', ['design_request_id' => $id, 'designer_id' => $designer, 'end_reason' => 'reassigned']);
        $this->assertSame(90, (int) DB::table('design_request_allocations')->where('design_request_id', $id)->sum('minutes'));
        $this->requestFrom('designer', 'GET', "/api/portal/messages/conversations/$conversation/messages")->assertNotFound();
        $this->requestFrom('spv', 'POST', "$task/start")->assertOk();
        $this->assertDatabaseHas('design_work_sessions', ['design_request_id' => $id, 'active_designer_id' => $replacement]);
    }

    public function test_design_capacity_counts_pending_briefs_and_revalidates_manual_target_at_acc(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $this->setUpPortal();
        $designer = $this->submitCreative('designer', 'employee-two');
        $this->login('owner', 'employee-one');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $manager = $this->submitCreative('manager', 'employee-three');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $this->approve('admin', $manager, 'manager')->assertOk();
        $root = '/api/portal/odcs/design';
        $makeDraft = function (string $category, string $mode, ?string $date = null) use ($root, $designer): int {
            return $this->requestFrom('owner', 'POST', "$root/drafts", [
                'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => $category,
                'title' => 'Synthetic Design', 'brief' => 'Synthetic brief', 'mode' => $mode, 'requested_date' => $date,
            ])->assertCreated()->json('id');
        };
        $manual = $makeDraft('demo-low', 'manual', '2026-12-04');
        $this->requestFrom('owner', 'GET', "$root/drafts/$manual/estimate")->assertServiceUnavailable();
        config(['app.development_design_calendar' => [
            'holidays' => ['2026-12-07'], 'unavailable' => [$designer => ['2026-12-08']],
            'categories' => [
                'demo-low' => ['quadrant' => 3, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]],
                'demo-high' => ['quadrant' => 1, 'minutes' => 360, 'revisions' => 2, 'designers' => [$designer]],
                'demo-long' => ['quadrant' => 3, 'minutes' => 300, 'revisions' => 2, 'designers' => [$designer]],
            ],
        ]]);
        $this->requestFrom('manager', 'GET', "$root/drafts/$manual/estimate")->assertNotFound();
        $this->requestFrom('owner', 'GET', "$root/drafts/$manual/estimate")->assertOk()
            ->assertExactJson(['earliest_date' => '2026-12-04', 'manual_feasible' => true]);
        $low = $this->requestFrom('owner', 'POST', "$root/drafts/$manual/submit", ['revision' => 1])->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', "$root/drafts/$manual/submit", ['revision' => 1])->assertOk()->assertJsonPath('id', $low);
        $this->requestFrom('owner', 'PATCH', "$root/drafts/$manual", ['revision' => 1, 'brief' => 'Modified'])->assertConflict();
        $priority = $makeDraft('demo-high', 'auto');
        $high = $this->requestFrom('owner', 'POST', "$root/drafts/$priority/submit", ['revision' => 1])->assertCreated()->json('id');
        $this->assertDatabaseCount('design_request_allocations', 0);
        $this->requestFrom('manager', 'GET', "$root/requests/$low")->assertNotFound();
        $this->requestFrom('manager', 'GET', "$root/requests")->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('designer', 'GET', "$root/requests?status=pending")->assertOk()->assertJsonPath('total', 2);
        $this->requestFrom('designer', 'POST', "$root/requests/$low/acc")->assertUnprocessable()->assertJsonPath('earliest_date', '2026-12-05');
        $this->assertDatabaseCount('design_request_allocations', 0);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseHas('design_requests', ['id' => $low, 'status' => 'pending']);
        $this->requestFrom('designer', 'POST', "$root/requests/$high/acc")->assertOk()->assertJsonPath('status', 'queued');
        $this->requestFrom('designer', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('active_work.0.id', $high)->assertJsonPath('active_work.0.module', 'design');
        $this->requestFrom('owner', 'GET', '/api/portal/home')->assertOk()->assertJsonCount(0, 'active_work');
        $this->requestFrom('owner', 'PATCH', "$root/requests/$low/target", ['requested_date' => '2026-12-05'])->assertOk();
        $accepted = $this->requestFrom('designer', 'POST', "$root/requests/$low/acc")->assertOk()->assertJsonPath('status', 'queued')->json('conversation_id');
        $this->requestFrom('designer', 'POST', "$root/requests/$low/acc")->assertOk()->assertJsonPath('conversation_id', $accepted);
        $this->assertDatabaseHas('design_request_allocations', ['design_request_id' => $low, 'work_date' => '2026-12-04', 'minutes' => 60]);
        $this->assertDatabaseHas('design_request_allocations', ['design_request_id' => $low, 'work_date' => '2026-12-05', 'minutes' => 60]);
        $url = "$root/requests/$low/target-changes";
        $change = ['key' => (string) Str::uuid(), 'requested_date' => '2026-12-09', 'reason' => 'Synthetic deadline change'];
        $this->requestFrom('designer', 'POST', $url, $change)->assertForbidden();
        $request = $this->requestFrom('owner', 'POST', $url, $change)->assertCreated()->assertJsonPath('status', 'pending')
            ->assertJsonPath('previous_target', '2026-12-05')->json('id');
        $this->requestFrom('owner', 'POST', $url, $change)->assertOk()->assertJsonPath('id', $request);
        $this->requestFrom('owner', 'POST', $url, array_replace($change, ['reason' => 'Different reason']))->assertConflict();
        $this->requestFrom('owner', 'POST', $url, array_replace($change, ['key' => (string) Str::uuid()]))->assertConflict();
        $this->assertDatabaseHas('design_requests', ['id' => $low, 'status' => 'queued', 'target_date' => '2026-12-05']);
        $decision = "$url/$request/decision";
        $this->requestFrom('designer', 'POST', $decision, ['decision' => 'approved'])->assertForbidden();
        $this->requestFrom('manager', 'POST', $decision, ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->requestFrom('manager', 'POST', $decision, ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->requestFrom('manager', 'POST', $decision, ['decision' => 'rejected'])->assertConflict();
        $this->assertDatabaseHas('design_requests', ['id' => $low, 'status' => 'queued', 'target_date' => '2026-12-09']);
        $this->assertDatabaseHas('design_target_changes', ['id' => $request, 'decided_by' => $manager, 'previous_target' => '2026-12-05', 'requested_date' => '2026-12-09']);
        $earlier = array_replace($change, ['key' => (string) Str::uuid(), 'requested_date' => '2026-12-04']);
        $earlierId = $this->requestFrom('owner', 'POST', $url, $earlier)->assertCreated()->json('id');
        $this->requestFrom('manager', 'POST', "$url/$earlierId/decision", ['decision' => 'approved'])->assertConflict();
        $this->requestFrom('manager', 'POST', "$url/$earlierId/decision", ['decision' => 'rejected'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertDatabaseHas('design_requests', ['id' => $low, 'target_date' => '2026-12-09']);
        $this->assertSame(2, DB::table('design_request_allocations')->where('design_request_id', $low)->count());
        $long = $makeDraft('demo-long', 'manual', '2026-12-08');
        $this->requestFrom('owner', 'GET', "$root/drafts/$long/estimate")->assertOk()
            ->assertExactJson(['earliest_date' => '2026-12-09', 'manual_feasible' => false]);
        $this->assertDatabaseCount('conversations', 2);
        $this->assertDatabaseCount('fixture_design_requests', 0);
    }

    public function test_design_return_releases_simulated_capacity_and_acc_checks_the_brief_version(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $this->setUpPortal();
        $designer = $this->submitCreative('designer', 'employee-two');
        $manager = $this->submitCreative('manager', 'employee-three');
        $this->login('owner', 'employee-one');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $this->approve('admin', $manager, 'manager')->assertOk();
        config(['app.development_design_calendar' => [
            'holidays' => [], 'categories' => ['demo' => ['quadrant' => 2, 'minutes' => 300, 'revisions' => 1, 'designers' => [$designer]]],
        ]]);
        $root = '/api/portal/odcs/design';
        $payload = [
            'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => 'demo',
            'title' => 'Initial title', 'brief' => 'Initial brief', 'mode' => 'auto', 'reference_links' => ['https://example.test/design'],
        ];
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", $payload)->assertCreated()->json('id');
        $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
        $next = $this->requestFrom('owner', 'POST', "$root/drafts", array_replace($payload, ['key' => (string) Str::uuid()]))->assertCreated()->json('id');
        $this->requestFrom('owner', 'GET', "$root/drafts/$next/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-05');
        $return = ['brief_version' => 1, 'reason' => 'Clarify the deliverable'];
        $this->requestFrom('owner', 'POST', "$root/requests/$id/return", $return)->assertForbidden();
        $this->requestFrom('designer', 'POST', "$root/requests/$id/return", $return)->assertOk()->assertJsonPath('status', 'returned');
        $this->requestFrom('designer', 'POST', "$root/requests/$id/return", $return)->assertOk();
        $this->requestFrom('owner', 'GET', "$root/drafts/$next/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-04');
        $this->assertDatabaseCount('design_request_allocations', 0);
        $this->assertDatabaseCount('conversations', 0);

        $changes = ['brief_version' => 1, 'title' => 'Updated title', 'brief' => 'Updated brief'];
        $this->requestFrom('owner', 'POST', "$root/requests/$id/resubmit", $changes)->assertOk()->assertJsonPath('brief_version', 2)
            ->assertJsonPath('reference_links.0', 'https://example.test/design');
        $this->requestFrom('owner', 'POST', "$root/requests/$id/resubmit", $changes)->assertOk()->assertJsonPath('brief_version', 2);
        $this->requestFrom('designer', 'POST', "$root/requests/$id/acc", ['brief_version' => 1])->assertConflict();
        $this->requestFrom('designer', 'POST', "$root/requests/$id/acc", ['brief_version' => 2])->assertOk()->assertJsonPath('status', 'queued');
        $this->requestFrom('admin', 'GET', "$root/requests/$id/briefs")->assertNotFound();
        $this->requestFrom('designer', 'GET', "$root/requests/$id/briefs")->assertOk()->assertJsonPath('data.0.brief', 'Updated brief')
            ->assertJsonPath('data.1.brief', 'Initial brief');
        $this->requestFrom('owner', 'GET', "$root/requests/$id/history")->assertOk()->assertJsonPath('total', 4)
            ->assertJsonPath('data.2.reason', 'Clarify the deliverable');
        $this->assertDatabaseCount('conversations', 1);
        $group = DB::table('design_requests')->where('id', $id)->value('conversation_id');
        $messages = "/api/portal/messages/conversations/$group/messages";
        $inbox = '/api/portal/notifications';
        $notice = DB::table('notifications')->where(['type' => 'design_brief_ready', 'target' => (string) $id])->latest('id')->value('id');
        $this->assertSame(2, DB::table('notifications')->where(['type' => 'design_brief_ready', 'target' => (string) $id])->count());
        $this->requestFrom('designer', 'POST', "$inbox/$notice/open")->assertOk()->assertJsonPath('destination', "$root/requests/$id");
        $this->requestFrom('admin', 'POST', "$inbox/$notice/open")->assertNotFound();
        $payload = ['client_send_id' => (string) Str::uuid(), 'body' => 'Synthetic Design discussion'];
        $this->requestFrom('admin', 'POST', $messages, $payload)->assertNotFound();
        $sent = $this->requestFrom('owner', 'POST', $messages, $payload)->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', $messages, $payload)->assertOk()->assertJsonPath('id', $sent);
        $this->requestFrom('designer', 'GET', $messages)->assertOk()->assertJsonPath('data.0.id', $sent);
        $this->requestFrom('admin', 'GET', $messages)->assertOk()->assertJsonPath('data.0.id', $sent);
        $this->requestFrom('designer', 'GET', '/api/portal/messages/conversations')->assertOk()->assertJsonFragment(['type' => 'design']);
        $this->assertDatabaseCount('messages', 1);
        $this->assertSame(1, DB::table('notifications')->where(['type' => 'design_message', 'target' => (string) $group])->count());

        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$designer/transfer", [
            'department_code' => 'demo-business', 'reason' => 'Synthetic departure',
        ])->assertNoContent();
        $review = DB::table('notifications')->where('type', 'design_assignment_review_required')->sole();
        $this->assertDatabaseHas('notification_recipients', ['notification_id' => $review->id, 'user_id' => $manager]);
        $this->requestFrom('manager', 'POST', "$inbox/$review->id/open")->assertOk()
            ->assertJsonPath('destination', '/api/portal/dashboard/leadership/design');
        $this->requestFrom('owner', 'POST', "$inbox/$review->id/open")->assertNotFound();
        $this->assertDatabaseHas('design_requests', ['id' => $id, 'status' => 'queued', 'designer_id' => $designer]);
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$designer/transfer", [
            'department_code' => 'demo-business', 'reason' => 'Synthetic departure',
        ])->assertNoContent();
        $this->assertSame(1, DB::table('notifications')->where('type', 'design_assignment_review_required')->count());
        $this->requestFrom('designer', 'GET', $messages)->assertNotFound();
        $this->requestFrom('designer', 'GET', "$root/requests/$id")->assertNotFound();
        $this->requestFrom('designer', 'POST', "$inbox/$notice/open")->assertNotFound()->assertJsonPath('code', 'target_unavailable');
        $this->requestFrom('owner', 'GET', $messages)->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('owner', 'POST', $messages, array_replace($payload, ['client_send_id' => (string) Str::uuid()]))->assertForbidden();
    }

    public function test_design_work_timer_and_spv_revisions_preserve_the_first_delivery_sla(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => [
            'holidays' => [], 'categories' => [
                'demo-long' => ['quadrant' => 1, 'minutes' => 480, 'revisions' => 1, 'designers' => [$designer]],
                'demo-short' => ['quadrant' => 2, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]],
            ],
        ]]);
        $root = '/api/portal/odcs/design';
        $queue = function (string $category) use ($root, $designer): string {
            $draft = $this->requestFrom('owner', 'POST', "$root/drafts", [
                'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => $category,
                'title' => 'Synthetic work', 'brief' => 'Synthetic work scope', 'mode' => 'auto',
            ])->assertCreated()->json('id');
            $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
            $task = "$root/requests/$id";
            $this->requestFrom('designer', 'POST', "$task/acc")->assertOk();

            return $task;
        };
        $first = $queue('demo-long');
        $second = $queue('demo-short');
        $firstId = (int) basename($first);
        $this->requestFrom('owner', 'POST', "$first/start")->assertForbidden();
        $this->requestFrom('designer', 'POST', "$second/start")->assertConflict();
        $this->requestFrom('designer', 'POST', "$first/start")->assertOk()->assertJsonPath('sla_due_at', '2026-12-05 03:00:00');
        $this->requestFrom('designer', 'POST', "$first/start")->assertOk();
        $this->assertDatabaseCount('design_work_sessions', 1);

        $this->travel(1)->hour();
        $output = ['key' => (string) Str::uuid(), 'output' => 'Synthetic unpublished output'];
        $this->requestFrom('designer', 'POST', "$first/outputs", $output)->assertCreated()->assertJsonPath('status', 'spv_review')
            ->assertJsonPath('first_delivered_at', null);
        $this->requestFrom('designer', 'POST', "$first/outputs", $output)->assertOk()->assertJsonPath('output_version', 1);
        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('spv', 'GET', "$first/outputs")->assertOk()->assertJsonPath('total', 1);
        $secondDue = $this->requestFrom('designer', 'POST', "$second/start")->assertOk()->json('sla_due_at');
        $this->requestFrom('admin', 'POST', "$first/review-spv", ['version' => 1, 'decision' => 'approve'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$first/review-spv", ['version' => 1, 'decision' => 'revise', 'reason' => 'Clarify typography'])
            ->assertOk()->assertJsonPath('status', 'spv_revision')->assertJsonPath('first_delivered_at', null);
        $this->requestFrom('designer', 'GET', "$second/timing")->assertOk()->assertJsonPath('status', 'paused')
            ->assertJsonPath('sla_due_at', $secondDue)->assertJsonPath('work_sessions.data.0.trigger_design_id', $firstId);
        $this->requestFrom('designer', 'POST', "$second/start")->assertConflict();
        $this->requestFrom('designer', 'POST', "$first/start")->assertOk()->assertJsonPath('sla_due_at', '2026-12-05 03:00:00');
        $this->requestFrom('designer', 'POST', "$first/outputs", ['key' => (string) Str::uuid(), 'output' => 'Synthetic corrected output'])
            ->assertCreated()->assertJsonPath('output_version', 2);
        $this->requestFrom('spv', 'POST', "$first/review-spv", ['version' => 1, 'decision' => 'approve'])->assertConflict();
        $this->requestFrom('spv', 'POST', "$first/review-spv", ['version' => 2, 'decision' => 'approve'])->assertOk()
            ->assertJsonPath('status', 'orderer_review')->assertJsonPath('first_delivered_version', 2)->assertJsonPath('sla_met', true);
        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.version', 2);
        $this->requestFrom('designer', 'POST', "$second/start")->assertOk()->assertJsonPath('sla_due_at', $secondDue);
        $this->assertSame(1, DB::table('design_work_sessions')->whereNotNull('active_designer_id')->count());

        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()
            ->assertJsonPath('data.0.orderer_due_at', '2026-12-05 02:00:00');
        $minor = ['version' => 2, 'decision' => 'revise', 'revision_kind' => 'minor', 'reason' => 'Adjust spacing'];
        $this->requestFrom('designer', 'POST', "$first/review-orderer", $minor)->assertNotFound();
        $this->requestFrom('owner', 'POST', "$first/review-orderer", ['version' => 1] + $minor)->assertNotFound();
        $this->requestFrom('owner', 'POST', "$first/review-orderer", array_diff_key($minor, ['revision_kind' => true]))->assertUnprocessable();
        $this->requestFrom('owner', 'POST', "$first/review-orderer", $minor)->assertOk()->assertJsonPath('status', 'minor_estimate')
            ->assertJsonPath('first_delivered_version', 2);
        $this->requestFrom('owner', 'POST', "$first/review-orderer", $minor)->assertOk();
        $this->requestFrom('owner', 'POST', "$first/review-orderer", ['reason' => 'Changed request'] + $minor)->assertConflict();
        $this->requestFrom('designer', 'GET', "$first/outputs")->assertOk()->assertJsonPath('data.0.orderer_outcome', 'minor_in_quota');
        $this->assertDatabaseCount('design_orderer_reviews', 1);
        $this->assertDatabaseHas('notifications', ['event_key' => "design:$firstId:2:design_output_decided", 'target' => (string) $firstId]);

        $estimate = ['version' => 2, 'minutes' => 600, 'can_split' => true];
        $this->requestFrom('owner', 'POST', "$first/estimate-minor", $estimate)->assertForbidden();
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", ['version' => 1] + $estimate)->assertConflict();
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", ['can_split' => false] + $estimate)->assertConflict();
        $revisionId = $this->requestFrom('designer', 'POST', "$first/estimate-minor", $estimate)->assertCreated()
            ->assertJsonPath('planned_start_date', '2026-12-04')->assertJsonPath('estimated_date', '2026-12-07')->json('id');
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", $estimate)->assertOk()->assertJsonPath('id', $revisionId);
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", ['minutes' => 90] + $estimate)->assertConflict();
        $this->assertDatabaseHas('design_revision_allocations', ['revision_id' => $revisionId, 'work_date' => '2026-12-05', 'minutes' => 180]);
        $this->requestFrom('designer', 'POST', "$first/start")->assertConflict();

        $this->requestFrom('designer', 'POST', "$second/outputs", ['key' => (string) Str::uuid(), 'output' => 'Second result'])->assertCreated();
        $approve = ['version' => 1, 'decision' => 'approve'];
        $this->requestFrom('spv', 'POST', "$second/review-spv", $approve)->assertOk();
        $third = $queue('demo-long');
        $this->requestFrom('designer', 'POST', "$third/start")->assertConflict();
        $this->requestFrom('designer', 'POST', "$first/start")->assertOk()->assertJsonPath('sla_due_at', '2026-12-05 03:00:00');
        $this->requestFrom('designer', 'GET', "$first/timing")->assertOk()->assertJsonPath('work_sessions.data.0.kind', 'orderer_revision')
            ->assertJsonPath('work_sessions.data.0.revision_id', $revisionId);
        $this->requestFrom('designer', 'POST', "$first/outputs", ['key' => (string) Str::uuid(), 'output' => 'Minor result'])->assertCreated()
            ->assertJsonPath('output_version', 3);
        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()->assertJsonPath('data.0.version', 2);
        $this->requestFrom('spv', 'POST', "$first/review-spv", ['version' => 3] + $approve)->assertOk()->assertJsonPath('first_delivered_version', 2);
        $this->requestFrom('owner', 'GET', "$first/outputs")->assertOk()->assertJsonPath('data.1.resolved_output_version', 3);
        $this->requestFrom('owner', 'POST', "$first/review-orderer", ['version' => 3] + $minor)->assertOk()->assertJsonPath('status', 'replacement');
        $this->requestFrom('designer', 'GET', "$first/outputs")->assertOk()->assertJsonPath('data.0.orderer_outcome', 'minor_over_quota');
        $this->requestFrom('designer', 'POST', "$first/estimate-minor", ['version' => 3] + $estimate)->assertConflict();

        $this->requestFrom('designer', 'POST', "$third/start")->assertOk();
        $this->requestFrom('designer', 'POST', "$third/outputs", ['key' => (string) Str::uuid(), 'output' => 'Third result',
            'file' => UploadedFile::fake()->createWithContent('synthetic.txt', 'Private design content')])->assertCreated();
        $this->requestFrom('owner', 'GET', "$third/outputs/1/file")->assertNotFound();
        $this->requestFrom('spv', 'POST', "$third/review-spv", $approve)->assertOk();
        $file = $this->requestFrom('owner', 'GET', "$third/outputs/1/file")->assertOk();
        $this->assertSame('Private design content', $file->getContent());
        $this->requestFrom('owner', 'POST', "$third/review-orderer", $approve)->assertOk()->assertJsonPath('status', 'handoff');
        $this->travel(24)->hours();
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', "$second/review-orderer", $approve)->assertConflict();
        $this->requestFrom('owner', 'GET', "$second/timing")->assertOk()->assertJsonPath('status', 'orderer_review');
        $this->requestFrom('owner', 'POST', "$third/review-orderer", $approve)->assertOk()->assertJsonPath('status', 'handoff');
        $this->assertDatabaseCount('design_orderer_reviews', 3);
        $this->requestFrom('owner', 'POST', "$third/handoff", ['version' => 1, 'mode' => 'softfile'])->assertNoContent();
        $this->login('designer', 'employee-one');
        $this->requestFrom('designer', 'POST', "$third/handoff/confirm", [])->assertNotFound();
        $this->requestFrom('owner', 'POST', "$third/handoff/confirm", [])->assertNoContent();
        $blockedDraft = $this->requestFrom('owner', 'POST', "$root/drafts", ['key' => (string) Str::uuid(), 'title' => 'Pending rating'])->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', "$root/drafts/$blockedDraft/submit", ['revision' => 1])->assertConflict()->assertJsonPath('message', 'Rate the completed Design task before submitting a new request.');
        $this->requestFrom('owner', 'POST', "$third/rating", ['stars' => 5])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$third/rating", ['stars' => 5])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$third/rating", ['stars' => 4])->assertConflict();
    }

    public function test_design_replacement_is_atomic_and_keeps_the_original_delivery_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        $calendar = [
            'holidays' => [],
            'categories' => ['demo' => ['quadrant' => 2, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]]],
        ];
        config(['app.development_design_calendar' => $calendar]);
        $root = '/api/portal/odcs/design';
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", [
            'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => 'demo',
            'title' => 'Original work', 'brief' => 'Original scope', 'mode' => 'auto',
        ])->assertCreated()->json('id');
        $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
        $task = "$root/requests/$id";
        $this->requestFrom('designer', 'POST', "$task/acc")->assertOk();
        $sla = $this->requestFrom('designer', 'POST', "$task/start")->assertOk()->json('sla_due_at');
        $this->requestFrom('designer', 'POST', "$task/outputs", ['key' => (string) Str::uuid(), 'output' => 'Original result'])->assertCreated();
        $this->requestFrom('spv', 'POST', "$task/review-spv", ['version' => 1, 'decision' => 'approve'])->assertOk();
        $this->requestFrom('owner', 'POST', "$task/review-orderer", [
            'version' => 1, 'decision' => 'revise', 'revision_kind' => 'major', 'reason' => 'Need another format',
        ])->assertOk()->assertJsonPath('status', 'replacement');
        $proposal = [
            'key' => (string) Str::uuid(), 'version' => 1, 'reason' => 'Additional deliverable',
            'title' => 'Replacement work', 'brief' => 'The new format', 'designer_id' => $designer,
            'category_code' => 'demo', 'mode' => 'auto',
        ];
        $this->requestFrom('owner', 'POST', "$task/replacements", $proposal)->assertForbidden();
        $this->requestFrom('designer', 'POST', "$task/replacements", ['version' => 2] + $proposal)->assertConflict();
        $first = $this->requestFrom('designer', 'POST', "$task/replacements", $proposal)->assertCreated()->json('id');
        $this->requestFrom('designer', 'POST', "$task/replacements", $proposal)->assertOk()->assertJsonPath('id', $first);
        $this->requestFrom('designer', 'POST', "$task/replacements", ['key' => (string) Str::uuid()] + $proposal)->assertConflict();
        $this->requestFrom('spv', 'GET', "$root/replacements?status=pending")->assertOk()
            ->assertJsonPath('data.0.trigger', 'major_scope')->assertJsonPath('data.0.orderer_reason', 'Need another format');
        $this->assertDatabaseCount('design_requests', 1);
        $this->requestFrom('admin', 'POST', "$task/replacements/$first/decision", ['decision' => 'approved'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$task/replacements/$first/decision", ['decision' => 'rejected'])->assertUnprocessable();
        $this->requestFrom('spv', 'POST', "$task/replacements/$first/decision", ['decision' => 'rejected', 'reason' => 'Clarify the scope'])->assertOk()
            ->assertJsonPath('status', 'rejected')->assertJsonPath('replacement_design_id', null);
        $this->requestFrom('owner', 'GET', $task)->assertOk()->assertJsonPath('status', 'replacement');

        $second = $this->requestFrom('designer', 'POST', "$task/replacements", ['key' => (string) Str::uuid()] + $proposal)->assertCreated()->json('id');
        $cancellation = $this->requestFrom('owner', 'POST', "$task/cancellations", ['key' => (string) Str::uuid()])->assertCreated()->json('id');
        $decision = ['decision' => 'approved'];
        config(['app.development_design_calendar.categories' => []]);
        $this->requestFrom('spv', 'POST', "$task/replacements/$second/decision", $decision)->assertUnprocessable();
        $this->assertDatabaseCount('design_request_drafts', 1);
        $this->assertDatabaseCount('design_requests', 1);
        $this->assertDatabaseHas('design_replacement_proposals', ['id' => $second, 'status' => 'pending']);
        config(['app.development_design_calendar' => $calendar]);
        $replacement = $this->requestFrom('spv', 'POST', "$task/replacements/$second/decision", $decision)->assertOk()->json('replacement_design_id');
        $this->assertNotNull($replacement);
        $this->requestFrom('spv', 'POST', "$task/replacements/$second/decision", $decision)->assertOk()->assertJsonPath('replacement_design_id', $replacement);
        $this->requestFrom('spv', 'POST', "$task/replacements/$second/decision", ['decision' => 'rejected', 'reason' => 'Changed'])->assertConflict();
        $this->requestFrom('owner', 'GET', "$root/requests/$replacement")->assertOk()->assertJsonPath('status', 'pending')
            ->assertJsonPath('replaces_design_id', $id)->assertJsonPath('conversation_id', null);
        $this->requestFrom('owner', 'GET', $task)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('replacement_design_id', $replacement);
        $this->requestFrom('owner', 'GET', "$task/timing")->assertOk()->assertJsonPath('first_delivered_version', 1)->assertJsonPath('sla_due_at', $sla);
        $this->requestFrom('owner', 'GET', "$task/history")->assertOk()->assertJsonPath('data.0.kind', 'replaced');
        $this->assertDatabaseHas('design_request_briefs', ['design_request_id' => $replacement, 'version' => 1, 'author_id' => $designer]);
        $this->assertDatabaseCount('design_requests', 2);
        $this->assertDatabaseCount('design_orderer_reviews', 1);
        $this->assertDatabaseHas('design_cancellations', ['id' => $cancellation, 'status' => 'superseded']);
        $rework = "$root/requests/$replacement";
        $this->requestFrom('owner', 'POST', "$task/rating", ['stars' => 5])->assertConflict();
        $this->requestFrom('designer', 'POST', "$rework/acc")->assertOk();
        $this->requestFrom('designer', 'POST', "$rework/start")->assertOk();
        $this->requestFrom('designer', 'POST', "$rework/outputs", ['key' => (string) Str::uuid(), 'output' => 'Replacement result'])->assertCreated();
        $this->requestFrom('spv', 'POST', "$rework/review-spv", ['version' => 1, 'decision' => 'approve'])->assertOk();
        $this->requestFrom('owner', 'POST', "$rework/review-orderer", ['version' => 1, 'decision' => 'approve'])->assertOk();
        $this->requestFrom('owner', 'POST', "$rework/handoff", ['version' => 1, 'mode' => 'print'])->assertUnprocessable();
        $this->requestFrom('owner', 'POST', "$rework/handoff", ['version' => 1, 'mode' => 'print', 'ga_reference' => 'GA-SYNTHETIC'])->assertNoContent();
        $this->requestFrom('owner', 'POST', "$rework/handoff/confirm")->assertNotFound();
        $this->requestFrom('designer', 'POST', "$rework/handoff/confirm")->assertNoContent();
        $this->requestFrom('owner', 'POST', "$rework/rating", ['stars' => 5])->assertNoContent();
        $this->requestFrom('owner', 'GET', $task)->assertOk()->assertJsonPath('rating', 5);
        $this->requestFrom('owner', 'GET', $rework)->assertOk()->assertJsonPath('rating', 5);
    }

    public function test_design_manual_pauses_are_supervised_and_bound_to_the_active_work_session(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => [
            'holidays' => [],
            'categories' => ['demo' => ['quadrant' => 2, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]]],
        ]]);
        $root = '/api/portal/odcs/design';
        $draft = $this->requestFrom('owner', 'POST', "$root/drafts", [
            'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => 'demo',
            'title' => 'Timer test', 'brief' => 'Synthetic timer scope', 'mode' => 'auto',
        ])->assertCreated()->json('id');
        $design = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');
        $task = "$root/requests/$design";
        $this->requestFrom('designer', 'POST', "$task/acc")->assertOk();
        $sla = $this->requestFrom('designer', 'POST', "$task/start")->assertOk()->json('sla_due_at');
        $session = $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->json('work_sessions.data.0.id');
        $payload = ['key' => (string) Str::uuid(), 'session_id' => $session, 'reason' => 'Request a temporary break'];
        $pause = $this->requestFrom('designer', 'POST', "$task/pause-requests", $payload)->assertCreated()->assertJsonPath('status', 'pending')->json('id');
        $this->requestFrom('designer', 'POST', "$task/pause-requests", $payload)->assertOk()->assertJsonPath('id', $pause);
        $this->requestFrom('spv', 'GET', "$root/pause-requests?status=pending")->assertOk()->assertJsonPath('data.0.id', $pause);
        $this->requestFrom('owner', 'GET', "$root/pause-requests")->assertForbidden();
        $this->requestFrom('designer', 'POST', "$task/pause-requests/$pause/decision", ['decision' => 'approved'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$task/pause-requests/$pause/decision", ['decision' => 'rejected'])->assertOk();
        $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->assertJsonPath('status', 'working')->assertJsonPath('work_sessions.data.0.ended_at', null);

        $pause = $this->requestFrom('designer', 'POST', "$task/pause-requests", ['key' => (string) Str::uuid()] + $payload)->assertCreated()->json('id');
        $this->travel(10)->minutes();
        $this->requestFrom('spv', 'POST', "$task/pause-requests/$pause/decision", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('sla_due_at', $sla)
            ->assertJsonPath('work_sessions.data.0.ended_at', '2026-12-04 01:10:00');
        $this->travel(5)->minutes();
        $this->requestFrom('designer', 'POST', "$task/start")->assertOk()->assertJsonPath('sla_due_at', $sla);
        $resumed = $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->assertJsonPath('work_sessions.data.0.started_at', '2026-12-04 01:15:00')
            ->json('work_sessions.data.0.id');
        $this->assertDatabaseHas('design_work_pauses', ['id' => $pause, 'resume_session_id' => $resumed]);
        $this->requestFrom('designer', 'POST', "$task/pause-requests", ['key' => (string) Str::uuid()] + $payload)->assertConflict();

        $pending = $this->requestFrom('designer', 'POST', "$task/pause-requests", ['key' => (string) Str::uuid(), 'session_id' => $resumed])
            ->assertCreated()->json('id');
        $direct = ['key' => (string) Str::uuid(), 'session_id' => $resumed];
        $this->requestFrom('admin', 'POST', "$task/pause", $direct)->assertForbidden();
        $this->requestFrom('spv', 'POST', "$task/pause", $direct)->assertCreated()->assertJsonPath('source', 'direct');
        $this->requestFrom('spv', 'POST', "$task/pause", $direct)->assertOk();
        $this->requestFrom('spv', 'POST', "$task/pause-requests/$pending/decision", ['decision' => 'approved'])->assertConflict();
        $this->assertDatabaseHas('design_work_pauses', ['id' => $pending, 'status' => 'superseded']);
        $this->requestFrom('designer', 'POST', "$task/start")->assertOk();

        $lastSession = $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->json('work_sessions.data.0.id');
        $pending = $this->requestFrom('designer', 'POST', "$task/pause-requests", ['key' => (string) Str::uuid(), 'session_id' => $lastSession])
            ->assertCreated()->json('id');
        $this->requestFrom('designer', 'POST', "$task/outputs", ['key' => (string) Str::uuid(), 'output' => 'Synthetic output'])->assertCreated();
        $this->requestFrom('spv', 'POST', "$task/pause-requests/$pending/decision", ['decision' => 'approved'])->assertConflict();
        $this->requestFrom('designer', 'GET', "$task/timing")->assertOk()->assertJsonPath('status', 'spv_review')->assertJsonPath('sla_due_at', $sla);
    }

    public function test_design_cancellations_release_capacity_only_when_effective(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 08:00:00 Asia/Jakarta'));
        $designer = $this->setUpDesignReviewTeam();
        config(['app.development_design_calendar' => [
            'holidays' => [],
            'categories' => [
                'long' => ['quadrant' => 2, 'minutes' => 420, 'revisions' => 1, 'designers' => [$designer]],
                'short' => ['quadrant' => 2, 'minutes' => 120, 'revisions' => 1, 'designers' => [$designer]],
            ],
        ]]);
        $root = '/api/portal/odcs/design';
        $draft = function (string $category) use ($root, $designer): int {
            return $this->requestFrom('owner', 'POST', "$root/drafts", [
                'key' => (string) Str::uuid(), 'designer_id' => $designer, 'category_code' => $category,
                'title' => 'Cancellation test', 'brief' => 'Synthetic cancellation brief', 'mode' => 'auto',
            ])->assertCreated()->json('id');
        };
        $submit = function (int $draft) use ($root): string {
            $id = $this->requestFrom('owner', 'POST', "$root/drafts/$draft/submit", ['revision' => 1])->assertCreated()->json('id');

            return "$root/requests/$id";
        };
        $pending = $submit($draft('long'));
        $probe = $draft('short');
        $this->requestFrom('owner', 'GET', "$root/drafts/$probe/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-05');
        $payload = ['key' => (string) Str::uuid(), 'reason' => 'No longer needed'];
        $this->requestFrom('designer', 'POST', "$pending/cancellations", $payload)->assertNotFound();
        $first = $this->requestFrom('owner', 'POST', "$pending/cancellations", $payload)->assertCreated()->assertJsonPath('status', 'approved')->json('id');
        $this->requestFrom('owner', 'POST', "$pending/cancellations", $payload)->assertOk()->assertJsonPath('id', $first);
        $this->requestFrom('designer', 'POST', "$pending/acc")->assertConflict();
        $this->requestFrom('owner', 'GET', "$root/drafts/$probe/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-04');

        $working = $submit($draft('long'));
        $design = (int) basename($working);
        $this->requestFrom('designer', 'POST', "$working/acc")->assertOk();
        $this->requestFrom('designer', 'POST', "$working/start")->assertOk();
        $request = $this->requestFrom('owner', 'POST', "$working/cancellations", $payload)->assertCreated()->assertJsonPath('status', 'pending')->json('id');
        $this->requestFrom('owner', 'GET', "$root/drafts/$probe/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-05');
        $this->requestFrom('spv', 'GET', "$root/cancellations?status=pending")->assertOk()->assertJsonPath('data.0.id', $request);
        $this->requestFrom('admin', 'POST', "$working/cancellations/$request/decision", ['decision' => 'approved'])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$working/cancellations/$request/decision", ['decision' => 'rejected', 'reason' => 'Work still required'])->assertOk();
        $this->requestFrom('designer', 'GET', "$working/timing")->assertOk()->assertJsonPath('status', 'working')->assertJsonPath('work_sessions.data.0.ended_at', null);
        $request = $this->requestFrom('owner', 'POST', "$working/cancellations", ['key' => (string) Str::uuid()] + $payload)->assertCreated()->json('id');
        $this->travel(30)->minutes();
        $this->requestFrom('spv', 'POST', "$working/cancellations/$request/decision", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->requestFrom('spv', 'POST', "$working/cancellations/$request/decision", ['decision' => 'approved'])->assertOk();
        $this->requestFrom('designer', 'GET', "$working/timing")->assertOk()->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('work_sessions.data.0.ended_at', '2026-12-04 01:30:00')->assertJsonPath('work_sessions.data.0.end_reason', 'task_cancelled');
        $this->assertDatabaseHas('design_request_allocations', ['design_request_id' => $design, 'minutes' => 420]);
        $this->requestFrom('owner', 'GET', "$root/drafts/$probe/estimate")->assertOk()->assertJsonPath('earliest_date', '2026-12-04');
        $this->requestFrom('owner', 'GET', "$working/history")->assertOk()->assertJsonPath('data.0.kind', 'cancelled');

        $queued = $submit($probe);
        $this->requestFrom('designer', 'POST', "$queued/acc")->assertOk();
        $request = $this->requestFrom('owner', 'POST', "$queued/cancellations", $payload)->assertCreated()->json('id');
        $direct = ['key' => (string) Str::uuid()];
        $this->requestFrom('spv', 'POST', "$queued/cancel", $direct)->assertCreated()->assertJsonPath('status', 'approved');
        $this->requestFrom('spv', 'POST', "$queued/cancel", $direct)->assertOk();
        $this->requestFrom('spv', 'POST', "$queued/cancellations/$request/decision", ['decision' => 'approved'])->assertConflict();
        $this->assertDatabaseHas('design_cancellations', ['id' => $request, 'status' => 'superseded']);
    }

    public function test_creative_assessment_requires_an_explicit_rubric_and_publishes_an_immutable_snapshot(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00 Asia/Jakarta'));
        $this->setUpPortal();
        $designer = $this->submitCreative('designer', 'employee-one');
        $manager = $this->submitCreative('manager', 'employee-two');
        $this->login('hrd', 'employee-three');
        $this->requestFrom('hrd', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $hrd = DB::table('auth_identities')->where('username', 'employee-three')->value('user_id');
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $this->approve('admin', $manager, 'manager')->assertOk();
        $url = "/api/portal/creative-space/assessments/$designer/2026-12";
        $main = ['revision' => 0, 'scores' => ['collaborative' => 6, 'performance' => 7]];
        $this->requestFrom('manager', 'PUT', $url, $main)->assertServiceUnavailable();
        config(['app.development_creative_assessment_rubrics.2026-12' => ['version' => 'synthetic-v1', 'maximum' => ['collaborative' => 10, 'performance' => 10, 'hrd' => 10]]]);
        $this->requestFrom('manager', 'PUT', $url, $main)->assertOk()->assertJsonPath('revision', 1);
        $this->requestFrom('manager', 'POST', "$url/publish", ['revision' => 1])->assertConflict();
        $attendance = ['revision' => 1, 'scores' => ['hrd' => 9], 'attendance' => ['reference' => 'synthetic-period', 'present_days' => 3]];
        $this->requestFrom('hrd', 'PUT', $url, $attendance)->assertForbidden();
        $this->requestFrom('admin', 'PUT', "/api/portal/accounts/$hrd/assessment-hrd", ['granted' => true])->assertNoContent();
        $this->requestFrom('hrd', 'PUT', $url, $attendance)->assertOk()->assertJsonPath('revision', 2);
        $this->requestFrom('admin', 'POST', "$url/publish", ['revision' => 2])->assertForbidden();
        $this->requestFrom('manager', 'POST', "$url/publish", ['revision' => 2])->assertOk()->assertJsonPath('version', 1)->assertJsonPath('total', 22);
        $this->requestFrom('manager', 'POST', "$url/publish", ['revision' => 2])->assertOk()->assertJsonPath('version', 1);
        $report = "/api/portal/creative-space/reports/$designer/2026-12";
        $this->requestFrom('hrd', 'GET', $report)->assertForbidden();
        $this->requestFrom('designer', 'GET', $report)->assertOk()->assertJsonPath('total', 22);
        $this->requestFrom('designer', 'GET', "$report/summary")->assertOk()->assertExactJson(['version' => 1, 'total' => 22]);
        $this->requestFrom('admin', 'POST', "$url/correct", ['revision' => 2, 'reason' => 'Synthetic correction'])->assertOk()->assertJsonPath('revision', 3);
        $this->requestFrom('designer', 'GET', $report)->assertOk()->assertJsonPath('version', 1);
        $this->requestFrom('manager', 'PUT', $url, ['revision' => 3, 'scores' => ['performance' => 8]])->assertOk()->assertJsonPath('revision', 4);
        $this->requestFrom('manager', 'POST', "$url/publish", ['revision' => 4])->assertOk()->assertJsonPath('version', 2)->assertJsonPath('total', 23);
        $this->assertSame(22, json_decode(DB::table('creative_assessment_reports')->where('version', 1)->value('snapshot'), true)['total']);
        $this->requestFrom('designer', 'GET', "$report?version=1")->assertForbidden();
        $this->requestFrom('admin', 'GET', "$report?version=1")->assertOk()->assertJsonPath('total', 22);
        $pdf = $this->requestFrom('designer', 'GET', "$report/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('Total: 23', $pdf);
        $this->requestFrom('hrd', 'GET', "$report/pdf")->assertForbidden();
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$designer/resign")->assertNoContent();
        $this->requestFrom('designer', 'GET', $report)->assertUnauthorized();
        $this->requestFrom('manager', 'GET', $report)->assertOk()->assertJsonPath('version', 2);
        $this->assertDatabaseCount('fixture_assessment_reports', 0);
    }

    public function test_creative_work_profile_uses_one_internal_source_with_audited_updates(): void
    {
        $this->setUpPortal();
        $designer = $this->submitCreative('designer', 'employee-one');
        $manager = $this->submitCreative('manager', 'employee-two');
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $this->approve('admin', $manager, 'manager')->assertOk();
        $root = '/api/portal/creative-space';
        $url = "$root/showcase/$designer/work-profile";
        $payload = ['job_title' => 'Synthetic Designer', 'specializations' => ['packaging'], 'availability' => 'available'];
        $this->requestFrom('manager', 'PUT', $url, $payload)->assertServiceUnavailable();
        config(['app.development_creative_profile_specializations' => ['packaging']]);
        $this->requestFrom('designer', 'PUT', $url, $payload)->assertForbidden();
        $this->requestFrom('manager', 'PUT', $url, ['specializations' => ['unknown']] + $payload)->assertUnprocessable();
        $this->requestFrom('manager', 'PUT', $url, $payload)->assertOk()->assertJsonPath('member.availability', 'available');
        $this->requestFrom('manager', 'PUT', $url, $payload)->assertOk();
        $this->assertSame(1, DB::table('account_admin_events')->where('action', 'creative_work_profile_updated')->count());
        $this->requestFrom('designer', 'GET', "$root/directory")->assertOk()->assertJsonFragment(['job_title' => 'Synthetic Designer']);
        $this->requestFrom('designer', 'GET', "$root/showcase/$designer")->assertOk()->assertJsonPath('member.specializations.0', 'packaging')->assertJsonMissingPath('member.availability');
        $this->requestFrom('owner', 'GET', "$root/showcase/$designer")->assertForbidden();
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$designer/resign")->assertNoContent();
        $this->requestFrom('manager', 'GET', "$root/showcase/$designer")->assertNotFound();
        $this->assertDatabaseHas('creative_work_profiles', ['user_id' => $designer, 'job_title' => 'Synthetic Designer']);
    }

    public function test_creative_space_reads_live_membership_and_keeps_authorized_history(): void
    {
        $designer = $this->setUpDesignReviewTeam();
        $spv = DB::table('auth_identities')->where('username', 'employee-two')->value('user_id');
        $root = '/api/portal/creative-space';
        $this->requestFrom('owner', 'GET', "$root/directory")->assertForbidden();
        $this->requestFrom('admin', 'GET', "$root/directory")->assertForbidden();
        $this->requestFrom('spv', 'GET', "$root/directory")->assertOk()->assertJsonPath('total', 2);
        $this->requestFrom('designer', 'GET', "$root/showcase/$spv")->assertOk()
            ->assertExactJson(['member' => ['id' => $spv, 'name' => 'Synthetic Employee', 'photo_url' => null, 'job_title' => null, 'specializations' => []]]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aXcAAAAASUVORK5CYII=');
        $this->requestFrom('designer', 'POST', '/api/portal/account/photo', ['photo' => UploadedFile::fake()->createWithContent('portrait.png', $png)])->assertNoContent();
        $this->requestFrom('spv', 'GET', "$root/showcase/$designer")->assertOk()->assertJsonPath('member.photo_url', url("$root/showcase/$designer/photo"));
        $this->assertSame($png, $this->requestFrom('spv', 'GET', "$root/showcase/$designer/photo")->assertOk()->getContent());
        $this->requestFrom('owner', 'GET', "$root/showcase/$designer/photo")->assertForbidden();
        $this->requestFrom('spv', 'GET', "$root/showcase/$spv/photo")->assertNotFound();
        $this->requestFrom('owner', 'GET', "$root/showcase/$designer")->assertForbidden();
        $this->requestFrom('designer', 'GET', "$root/membership-history/$spv")->assertForbidden();
        $this->requestFrom('designer', 'PATCH', "$root/showcase/$designer/name", ['name' => 'Unauthorized edit'])->assertForbidden();
        $this->requestFrom('spv', 'PATCH', "$root/showcase/$spv/name", ['name' => 'Unauthorized edit'])->assertForbidden();
        $this->requestFrom('spv', 'PATCH', "$root/showcase/$designer/name", ['name' => 'Updated Designer', 'role' => 'manager'])->assertUnprocessable();
        $this->requestFrom('spv', 'PATCH', "$root/showcase/$designer/name", ['name' => 'Updated Designer'])->assertOk()
            ->assertJsonPath('member.name', 'Updated Designer');
        $this->requestFrom('spv', 'PATCH', "$root/showcase/$designer/name", ['name' => 'Updated Designer'])->assertOk();
        $this->assertDatabaseCount('account_admin_events', 1);
        $this->assertDatabaseHas('account_admin_events', ['user_id' => $designer, 'actor_id' => $spv, 'action' => 'creative_name_updated']);
        $this->requestFrom('spv', 'GET', "$root/directory?q=Updated")->assertOk()->assertJsonPath('data.0.id', $designer)->assertJsonPath('total', 1);
        $this->requestFrom('designer', 'GET', "$root/showcase/$designer")->assertOk()->assertJsonPath('member.name', 'Updated Designer');
        $this->requestFrom('designer', 'GET', '/api/portal/home')->assertOk()->assertJsonPath('role', 'creative_designer');

        $this->requestFrom('spv', 'POST', "/api/portal/accounts/$designer/resign")->assertNoContent();
        $this->requestFrom('designer', 'GET', "$root/directory")->assertUnauthorized();
        $this->requestFrom('spv', 'GET', "$root/showcase/$designer")->assertNotFound();
        $this->requestFrom('spv', 'GET', "$root/showcase/$designer/photo")->assertNotFound();
        $this->requestFrom('spv', 'GET', "$root/directory")->assertOk()->assertJsonPath('total', 1);
        $ended = $this->requestFrom('admin', 'GET', "$root/membership-history/$designer")->assertOk()->json('data.0.ended_at');
        $this->assertNotNull($ended);
        $this->requestFrom('spv', 'GET', "$root/membership-history/$designer")->assertOk()->assertJsonPath('data.0.ended_at', $ended);
        $this->travel(2)->minutes();
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$designer/reactivate", [
            'department_code' => 'creative', 'role' => 'creative_video',
        ])->assertNoContent();
        $this->login('designer-new', 'employee-one');
        $this->requestFrom('designer-new', 'GET', "$root/showcase/$designer")->assertOk()->assertJsonPath('member.id', $designer);
        $this->requestFrom('designer-new', 'GET', "$root/membership-history/$designer")->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.ended_at', $ended)->assertJsonPath('data.1.role', 'creative_video')->assertJsonPath('data.1.ended_at', null);
        $this->requestFrom('spv', 'GET', "$root/membership-history/$designer")->assertOk()->assertJsonPath('total', 1);
        $this->requestFrom('spv', 'PATCH', "$root/showcase/$designer/name", ['name' => 'Unauthorized edit'])->assertForbidden();
        $this->requestFrom('admin', 'PATCH', "$root/showcase/$designer/name", ['name' => 'Admin Corrected Name'])->assertOk()
            ->assertJsonPath('member.name', 'Admin Corrected Name');
        $this->assertDatabaseHas('account_admin_events', ['user_id' => $designer, 'action' => 'creative_name_updated']);
    }

    public function test_form_drafts_are_private_versioned_and_preview_only_valid_paths(): void
    {
        $this->setUpDesignReviewTeam();
        $root = '/api/portal/forms/drafts';
        $options = [['key' => 'yes', 'label' => 'Yes'], ['key' => 'no', 'label' => 'No']];
        $question = fn (string $key, string $type, array $extras = []): array => [
            'key' => $key, 'label' => ucfirst($key), 'type' => $type, 'required' => true,
        ] + $extras;
        $definition = [
            'title' => 'Synthetic workshop', 'description' => 'Choose the relevant sessions', 'confirmation' => 'Saved',
            'sections' => [
                ['key' => 'start', 'questions' => [$question('attend', 'single_choice', ['options' => $options])],
                    'branch' => ['question' => 'attend', 'option' => 'no', 'target' => 'confirm']],
                ['key' => 'schedule', 'questions' => [
                    $question('sessions', 'multiple_choice', ['options' => [['key' => 'first', 'label' => 'First'], ['key' => 'second', 'label' => 'Second']]]),
                    $question('date', 'date'),
                    $question('intro', 'short_text', ['max_length' => 10]),
                    $question('notes', 'paragraph'),
                ]],
                ['key' => 'confirm', 'questions' => [$question('done', 'dropdown', ['options' => $options])]],
            ],
        ];
        $payload = ['key' => (string) Str::uuid(), 'definition' => $definition];
        $this->requestFrom('owner', 'POST', $root, $payload)->assertForbidden();
        $this->requestFrom('designer', 'POST', $root, $payload)->assertForbidden();
        $draft = $this->requestFrom('spv', 'POST', $root, $payload)->assertCreated()->assertJsonPath('revision', 1)
            ->assertJsonPath('definition.allow_response_edit', false)->assertJsonPath('definition.mode', 'login')->json('id');
        $this->requestFrom('spv', 'POST', $root, ['definition' => array_reverse($definition, preserve_keys: true)] + $payload)->assertOk()
            ->assertJsonPath('id', $draft);
        $this->requestFrom('admin', 'GET', "$root/$draft")->assertNotFound();
        $this->requestFrom('spv', 'GET', $root)->assertOk()->assertJsonPath('data.0.id', $draft);
        $this->assertDatabaseCount('portal_form_drafts', 1);
        $this->assertDatabaseCount('fixture_forms', 0);

        $preview = "$root/$draft/preview";
        $skipped = ['attend' => 'no', 'done' => 'yes'];
        $this->requestFrom('spv', 'POST', $preview, ['revision' => 1, 'answers' => $skipped])->assertOk()->assertJsonPath('visible', ['attend', 'done']);
        $this->requestFrom('spv', 'POST', $preview, ['revision' => 1, 'answers' => $skipped + ['intro' => 'Hidden']])->assertUnprocessable();
        $this->requestFrom('spv', 'POST', $preview, ['revision' => 1, 'answers' => ['attend' => 'yes', 'done' => 'yes']])->assertUnprocessable();
        $answers = ['attend' => 'yes', 'sessions' => ['first', 'second'], 'date' => '2028-02-29', 'intro' => 'Synthetic', 'notes' => 'Sample paragraph', 'done' => 'yes'];
        $this->requestFrom('spv', 'POST', $preview, ['revision' => 1, 'answers' => $answers])->assertOk()
            ->assertJsonPath('visible', ['attend', 'sessions', 'date', 'intro', 'notes', 'done']);
        $this->requestFrom('spv', 'POST', $preview, ['revision' => 1, 'answers' => ['date' => '2027-02-29'] + $answers])->assertUnprocessable();
        $this->requestFrom('spv', 'POST', $preview, ['revision' => 1, 'answers' => ['sessions' => ['first', 'first']] + $answers])->assertUnprocessable();

        $invalid = $definition;
        $invalid['sections'][0]['branch']['target'] = 'start';
        $this->requestFrom('spv', 'PUT', "$root/$draft", ['revision' => 1, 'definition' => $invalid])->assertUnprocessable();
        $changes = ['mode' => 'public', 'title' => 'Updated workshop'] + $definition;
        $changes['sections'][0]['questions'][0]['options'][1]['label'] = 'Cannot attend';
        $this->requestFrom('spv', 'PUT', "$root/$draft", ['revision' => 1, 'definition' => $changes])->assertOk()->assertJsonPath('revision', 2);
        $this->requestFrom('spv', 'PUT', "$root/$draft", ['revision' => 1, 'definition' => $changes])->assertOk()->assertJsonPath('revision', 2);
        $this->requestFrom('spv', 'PUT', "$root/$draft", ['revision' => 1, 'definition' => $definition])->assertConflict();
        $this->requestFrom('spv', 'POST', $preview, ['revision' => 1, 'answers' => $skipped])->assertConflict();
        $this->requestFrom('spv', 'POST', $preview, ['revision' => 2, 'answers' => $skipped])->assertOk()->assertJsonPath('visible', ['attend', 'done']);
        $this->requestFrom('owner', 'GET', "$root/$draft")->assertForbidden();
        $this->assertDatabaseHas('portal_form_drafts', ['id' => $draft, 'revision' => 2]);
        $this->assertDatabaseCount('fixture_form_responses', 0);
    }

    public function test_form_owner_publishes_immutable_revisions_and_closes(): void
    {
        $this->setUpDesignReviewTeam();
        $root = '/api/portal/forms/drafts';
        $definition = ['title' => 'Synthetic', 'sections' => [['key' => 'main', 'questions' => [
            ['key' => 'q', 'label' => 'Question', 'type' => 'short_text', 'required' => true],
        ]]]];
        $id = $this->requestFrom('spv', 'POST', $root, ['key' => (string) Str::uuid(), 'definition' => $definition])->assertCreated()->json('id');
        $this->requestFrom('admin', 'POST', "$root/$id/publish", ['revision' => 1])->assertNotFound();
        $this->requestFrom('owner', 'POST', "$root/$id/publish", ['revision' => 1])->assertForbidden();
        $this->requestFrom('spv', 'POST', "$root/$id/preview", ['revision' => 1, 'answers' => ['q' => 'Example']])->assertOk();
        $this->assertDatabaseCount('fixture_form_responses', 0);
        $this->requestFrom('spv', 'POST', "$root/$id/publish", ['revision' => 1])->assertOk()->assertJsonPath('version', 1)->assertJsonPath('status', 'published');
        $responses = "/api/portal/forms/$id/responses";
        $submission = ['key' => (string) Str::uuid(), 'version' => 1, 'answers' => ['q' => 'Synthetic answer']];
        $this->requestFrom('anon', 'POST', $responses, $submission)->assertUnauthorized();
        $this->requestFrom('owner', 'POST', $responses, array_replace($submission, ['answers' => []]))->assertUnprocessable();
        $response = $this->requestFrom('owner', 'POST', $responses, $submission)->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', $responses, $submission)->assertOk()->assertJsonPath('id', $response);
        $this->requestFrom('owner', 'GET', $responses)->assertNotFound();
        $this->requestFrom('spv', 'GET', "$responses?version=2")->assertOk()->assertJsonPath('total', 0);
        $this->requestFrom('spv', 'GET', $responses)->assertOk()->assertJsonPath('data.0.answers.q', 'Synthetic answer')->assertJsonMissingPath('data.0.user_id');
        $this->requestFrom('owner', 'GET', "$responses/export")->assertNotFound();
        $csv = $this->requestFrom('spv', 'GET', "$responses/export?version=1")->assertOk()->streamedContent();
        $this->assertStringContainsString('Synthetic answer', $csv);
        $this->assertStringNotContainsString('user_id', $csv);
        $first = DB::table('portal_form_versions')->where('form_id', $id)->first();
        $definition['title'] = 'Second';
        $this->requestFrom('spv', 'PUT', "$root/$id", ['revision' => 1, 'definition' => $definition])->assertOk();
        $this->requestFrom('spv', 'POST', "$root/$id/publish", ['revision' => 1])->assertConflict();
        $this->requestFrom('spv', 'POST', "$root/$id/publish", ['revision' => 2])->assertOk()->assertJsonPath('version', 2);
        $this->requestFrom('owner', 'POST', $responses, array_replace($submission, ['version' => 2, 'key' => (string) Str::uuid()]))->assertConflict();
        $this->requestFrom('owner', 'PUT', "$responses/$response", ['answers' => ['q' => 'No edit by default']])->assertConflict();
        $this->assertDatabaseCount('portal_form_versions', 2);
        $this->assertSame($first->definition, DB::table('portal_form_versions')->where('id', $first->id)->value('definition'));
        $this->requestFrom('admin', 'POST', "$root/$id/close", ['revision' => 2])->assertNotFound();
        $this->requestFrom('spv', 'POST', "$root/$id/close", ['revision' => 1])->assertConflict();
        $this->requestFrom('spv', 'POST', "$root/$id/close", ['revision' => 2])->assertOk()->assertJsonPath('status', 'closed');
        $this->requestFrom('spv', 'POST', "$root/$id/publish", ['revision' => 2])->assertConflict();
    }

    public function test_form_response_access_is_scoped_and_edits_use_the_original_version(): void
    {
        $this->setUpDesignReviewTeam();
        $drafts = '/api/portal/forms/drafts';
        $definition = ['title' => 'Synthetic', 'allow_response_edit' => true, 'sections' => [['key' => 'main', 'questions' => [
            ['key' => 'q', 'label' => 'Question', 'type' => 'short_text', 'required' => true],
        ]]]];
        $id = $this->requestFrom('spv', 'POST', $drafts, ['key' => (string) Str::uuid(), 'definition' => $definition])->assertCreated()->json('id');
        $this->requestFrom('spv', 'POST', "$drafts/$id/publish", ['revision' => 1])->assertOk();
        $responses = "/api/portal/forms/$id/responses";
        $response = $this->requestFrom('owner', 'POST', $responses, ['key' => (string) Str::uuid(), 'version' => 1, 'answers' => ['q' => 'First']])->assertCreated()->json('id');
        $original = DB::table('portal_form_responses')->where('id', $response)->first();
        $definition['sections'][0]['questions'][0]['key'] = 'new';
        $this->requestFrom('spv', 'PUT', "$drafts/$id", ['revision' => 1, 'definition' => $definition])->assertOk();
        $this->requestFrom('spv', 'POST', "$drafts/$id/publish", ['revision' => 2])->assertOk();
        $this->requestFrom('owner', 'PUT', "$responses/$response", ['answers' => ['new' => 'Wrong version']])->assertUnprocessable();
        $this->requestFrom('admin', 'PUT', "$responses/$response", ['answers' => ['q' => 'Unowned']])->assertNotFound();
        $this->requestFrom('owner', 'PUT', "$responses/$response", ['answers' => ['q' => 'Edited']])->assertOk()->assertJsonPath('id', $response);
        $this->assertDatabaseHas('portal_form_responses', ['id' => $response, 'version_id' => $original->version_id, 'submitted_at' => $original->submitted_at]);
        $this->assertNotNull(DB::table('portal_form_responses')->where('id', $response)->value('edited_at'));

        $reader = DB::table('users')->where('id', '!=', $original->user_id)->whereIn('id', DB::table('auth_identities')->where('provider', 'local')->select('user_id'))->sole()->id;
        $grant = "$responses/access/$reader";
        $this->requestFrom('admin', 'PUT', $grant, ['read' => true, 'export' => true])->assertNotFound();
        $this->requestFrom('spv', 'PUT', $grant, ['read' => true, 'export' => false])->assertNoContent();
        $this->requestFrom('admin', 'GET', $responses)->assertOk()->assertJsonPath('data.0.answers.q', 'Edited');
        $this->requestFrom('admin', 'GET', "$responses/export")->assertNotFound();
        $this->requestFrom('spv', 'PUT', $grant, ['read' => true, 'export' => true])->assertNoContent();
        $this->requestFrom('admin', 'GET', "$responses/export")->assertOk();
        $this->assertDatabaseHas('portal_form_response_exports', ['form_id' => $id, 'actor_id' => $reader]);
        $this->requestFrom('spv', 'PUT', $grant, ['read' => false, 'export' => false])->assertNoContent();
        $this->requestFrom('admin', 'GET', $responses)->assertNotFound();
    }

    public function test_form_publication_rejects_empty_and_unsupported_anonymous_edit(): void
    {
        $this->setUpDesignReviewTeam();
        $root = '/api/portal/forms/drafts';
        $definition = ['title' => 'Synthetic', 'sections' => []];
        $id = $this->requestFrom('spv', 'POST', $root, ['key' => (string) Str::uuid(), 'definition' => $definition])->assertCreated()->json('id');
        $this->requestFrom('spv', 'POST', "$root/$id/publish", ['revision' => 1])->assertUnprocessable();
        $definition['mode'] = 'public';
        $definition['allow_response_edit'] = true;
        $definition['sections'] = [['key' => 'main', 'questions' => [['key' => 'q', 'label' => 'Question', 'type' => 'short_text', 'required' => true]]]];
        $this->requestFrom('spv', 'PUT', "$root/$id", ['revision' => 1, 'definition' => $definition])->assertOk();
        $this->requestFrom('spv', 'POST', "$root/$id/publish", ['revision' => 2])->assertUnprocessable();
        $this->assertDatabaseCount('portal_form_versions', 0);
    }

    public function test_public_form_accepts_only_current_open_version_and_admin_can_remove_response_manually(): void
    {
        $this->setUpDesignReviewTeam();
        $drafts = '/api/portal/forms/drafts';
        $definition = ['title' => 'Synthetic public', 'mode' => 'public', 'sections' => [['key' => 'main', 'questions' => [
            ['key' => 'q', 'label' => 'Question', 'type' => 'short_text', 'required' => true],
        ]]]];
        $form = $this->requestFrom('spv', 'POST', $drafts, ['key' => (string) Str::uuid(), 'definition' => $definition])->assertCreated()->json('id');
        $public = "/api/portal/forms/$form/public";
        $payload = ['version' => 1, 'key' => (string) Str::uuid(), 'answers' => ['q' => 'Synthetic public answer']];
        $this->requestFrom('anon', 'POST', $public, $payload)->assertNotFound();
        $this->requestFrom('spv', 'POST', "$drafts/$form/publish", ['revision' => 1])->assertOk();
        $this->requestFrom('anon', 'GET', $public)->assertOk()->assertJsonPath('version', 1);
        $id = $this->requestFrom('anon', 'POST', $public, $payload)->assertCreated()->json('id');
        $this->requestFrom('anon', 'POST', $public, $payload)->assertOk()->assertJsonPath('id', $id);
        $this->assertDatabaseHas('portal_form_responses', ['id' => $id, 'user_id' => null]);
        $responses = "/api/portal/forms/$form/responses";
        $this->requestFrom('anon', 'GET', "$responses/export")->assertUnauthorized();
        $this->requestFrom('anon', 'PUT', "$responses/$id", ['answers' => ['q' => 'Denied']])->assertUnauthorized();
        $this->requestFrom('spv', 'POST', "$drafts/$form/close", ['revision' => 1])->assertOk();
        $this->requestFrom('anon', 'POST', $public, $payload)->assertNotFound();
        $this->requestFrom('spv', 'DELETE', "$responses/$id", ['reason' => 'Synthetic retention action'])->assertForbidden();
        $this->requestFrom('admin', 'DELETE', "$responses/$id", ['reason' => 'Synthetic retention action'])->assertNoContent();
        $this->assertDatabaseMissing('portal_form_responses', ['id' => $id]);
        $this->assertDatabaseHas('portal_form_retention_events', ['form_id' => $form, 'response_id' => $id]);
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

    public function test_video_manager_assigns_scriptwriter_only_after_both_current_brief_approvals(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $writer = $this->submitCreative('writer', 'employee-two');
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $writer, 'creative_video_analyst')->assertOk();
        $root = '/api/portal/odcs/production/requests';
        $video = $this->requestFrom('owner', 'POST', $root, [
            'kind' => 'video', 'key' => (string) Str::uuid(), 'details' => [
                'title' => 'Synthetic video', 'purpose' => 'Training', 'duration_seconds' => 30,
                'concept' => 'Demonstration', 'distribution_channel' => 'Internal',
            ],
        ])->assertCreated()->json('id');
        $this->requestFrom('owner', 'POST', "$root/$video/submit", ['version' => 1])->assertOk();
        $assignment = ['version' => 1, 'user_id' => $writer, 'reason' => 'Initial assignment'];
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/scriptwriter", $assignment)->assertConflict();
        $this->requestFrom('owner', 'POST', "$root/$video/brief-acc", ['version' => 1])->assertOk();
        $this->requestFrom('manager', 'POST', "$root/$video/brief-acc", ['version' => 1])->assertOk();
        $this->requestFrom('admin', 'PUT', "$root/$video/assignments/scriptwriter", $assignment)->assertForbidden();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/scriptwriter", $assignment + [])->assertOk();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/editor", $assignment)->assertUnprocessable();
        $this->requestFrom('admin', 'POST', "/api/portal/accounts/$writer/transfer", ['department_code' => 'creative', 'role' => 'creative_video', 'reason' => 'Synthetic role change'])->assertNoContent();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/editor", $assignment)->assertOk();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/shooting", $assignment)->assertOk();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/shooting", $assignment)->assertOk();
        $this->assertSame(1, DB::table('video_assignment_events')->where('production_request_id', $video)->where('stage', 'shooting')->count());
        $this->requestFrom('manager', 'GET', "$root/$video/preproduction")->assertOk()->assertJsonPath('assignments.editor', $writer);
        $this->requestFrom('owner', 'GET', "$root/$video/preproduction")->assertOk()->assertJsonPath('approved_brief_version', 1);
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/scriptwriter", ['version' => 2, 'user_id' => $writer, 'reason' => 'Wrong version'])->assertConflict();
    }

    public function test_video_preproduction_material_is_written_only_by_assigned_scriptwriter_for_approved_version(): void
    {
        $this->setUpPortal();
        $manager = $this->submitCreative('manager', 'employee-one');
        $writer = $this->submitCreative('writer', 'employee-two');
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $manager, 'manager')->assertOk();
        $this->approve('admin', $writer, 'creative_video_analyst')->assertOk();
        $root = '/api/portal/odcs/production/requests';
        $video = $this->requestFrom('owner', 'POST', $root, ['kind' => 'video', 'key' => (string) Str::uuid(), 'details' => [
            'title' => 'Synthetic video', 'purpose' => 'Training', 'duration_seconds' => 30, 'concept' => 'Demo', 'distribution_channel' => 'Internal',
        ]])->assertCreated()->json('id');
        foreach (['submit', 'brief-acc'] as $action) {
            $this->requestFrom('owner', 'POST', "$root/$video/$action", ['version' => 1])->assertOk();
        }
        $this->requestFrom('manager', 'POST', "$root/$video/brief-acc", ['version' => 1])->assertOk();
        $this->requestFrom('manager', 'PUT', "$root/$video/assignments/scriptwriter", ['version' => 1, 'user_id' => $writer, 'reason' => 'Initial'])->assertOk();
        $material = ['version' => 1, 'storyline' => 'Story', 'dialogue' => 'Hello', 'tone' => 'Clear', 'message' => 'Message', 'target_script' => '2026-12-08', 'target_editing' => '2026-12-09', 'target_final' => '2026-12-10'];
        $this->requestFrom('owner', 'PUT', "$root/$video/preproduction", $material)->assertForbidden();
        $this->requestFrom('writer', 'PUT', "$root/$video/preproduction", array_replace($material, ['version' => 2]))->assertConflict();
        $this->requestFrom('writer', 'PUT', "$root/$video/preproduction", $material)->assertOk();
        $this->requestFrom('writer', 'GET', "$root/$video/preproduction")->assertOk()->assertJsonPath('material.storyline', 'Story');
        $priority = ['version' => 1, 'priority' => 2, 'reason' => 'Synthetic workload adjustment'];
        $this->requestFrom('writer', 'PUT', "$root/$video/preproduction/priority", $priority)->assertForbidden();
        $this->requestFrom('manager', 'PUT', "$root/$video/preproduction/priority", array_replace($priority, ['version' => 2]))->assertConflict();
        $this->requestFrom('manager', 'PUT', "$root/$video/preproduction/priority", $priority)->assertOk()->assertJsonPath('priority', 2);
        $this->requestFrom('writer', 'GET', "$root/$video/preproduction")->assertOk()->assertJsonPath('priority', 2);
    }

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

    public function test_portal_profile_photo_replace_and_remove_keep_previous_photo_on_failure(): void
    {
        $this->setUpPortal();
        $this->login('member', 'employee-one');
        $this->requestFrom('member', 'GET', '/api/portal/account/photo')->assertForbidden();
        $this->requestFrom('member', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $photo = '/api/portal/account/photo';
        $this->requestFrom('member', 'GET', $photo)->assertNotFound();
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('photo_url', null);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jWZ0AAAAASUVORK5CYII=', true);
        $this->requestFrom('member', 'POST', $photo, ['photo' => UploadedFile::fake()->createWithContent('portrait.png', $png)])->assertNoContent();
        $original = $this->requestFrom('member', 'GET', $photo)->assertOk()->assertHeader('Content-Type', 'image/png')->getContent();
        $this->requestFrom('member', 'GET', '/api/portal/account')->assertOk()->assertJsonPath('photo_url', url($photo));
        $this->requestFrom('member', 'POST', $photo, ['photo' => UploadedFile::fake()->createWithContent('invalid.txt', 'not an image')])->assertUnprocessable();
        $this->assertSame($original, $this->requestFrom('member', 'GET', $photo)->assertOk()->getContent());
        $replacement = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a7XcAAAAASUVORK5CYII=', true);
        $this->requestFrom('member', 'POST', $photo, ['photo' => UploadedFile::fake()->createWithContent('replacement.png', $replacement)])->assertNoContent();
        $this->assertSame($replacement, $this->requestFrom('member', 'GET', $photo)->assertOk()->getContent());
        $this->requestFrom('member', 'DELETE', $photo)->assertNoContent();
        $this->requestFrom('member', 'DELETE', $photo)->assertNoContent();
        $this->requestFrom('member', 'GET', $photo)->assertNotFound();
    }

    private function setUpDesignReviewTeam(): int
    {
        $this->setUpPortal();
        $designer = $this->submitCreative('designer', 'employee-one');
        $spv = $this->submitCreative('spv', 'employee-two');
        $this->login('owner', 'employee-three');
        $this->requestFrom('owner', 'POST', '/api/portal/onboarding', $this->profile('demo-business'))->assertOk();
        $this->login('admin', 'sample-admin');
        $this->approve('admin', $designer, 'creative_designer')->assertOk();
        $this->approve('admin', $spv, 'spv')->assertOk();

        return $designer;
    }

    private function setUpPortal(): void
    {
        $this->app->instance('env', 'local');
        $hash = Hash::make(self::PASSWORD);
        config([
            'app.development_admin' => true,
            'app.development_portal' => true,
            'app.development_doran_accounts' => [
                'employee-one' => ['subject' => 'employee-1', 'password_hash' => $hash],
                'employee-two' => ['subject' => 'employee-2', 'password_hash' => $hash],
                'employee-three' => ['subject' => 'employee-3', 'password_hash' => $hash],
            ],
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'session.driver' => 'database',
        ]);
        DB::table('departments')->insert([
            ['code' => 'creative', 'name' => 'Creative', 'is_active' => true],
            ['code' => 'demo-business', 'name' => 'Synthetic Business', 'is_active' => true],
            ['code' => 'demo-other', 'name' => 'Synthetic Other', 'is_active' => true],
            ['code' => 'demo-disabled', 'name' => 'Closed Department', 'is_active' => false],
        ]);
        $this->artisan('dev:provision-admin sample-admin')->expectsQuestion('Password', self::PASSWORD)->assertSuccessful();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    private function submitCreative(string $browser, string $username): int
    {
        $this->login($browser, $username);
        $this->requestFrom($browser, 'POST', '/api/portal/onboarding', $this->profile('creative'))->assertOk()->assertJsonPath('state', 'pending');

        return DB::table('auth_identities')->where('username', $username)->value('user_id');
    }

    private function profile(string $department): array
    {
        return ['name' => 'Synthetic Employee', 'department_code' => $department, 'whatsapp_number' => '+12025550141'];
    }

    private function approve(string $browser, int $candidate, string $role): TestResponse
    {
        return $this->requestFrom($browser, 'POST', "/api/portal/creative-approvals/$candidate/decision", ['decision' => 'approved', 'role' => $role]);
    }

    private function login(string $browser, string $username): void
    {
        $this->requestFrom($browser, 'POST', '/api/portal/login', ['username' => $username, 'password' => self::PASSWORD])->assertOk();
    }

    private function requestFrom(string $browser, string $method, string $uri, array $data = []): TestResponse
    {
        Auth::forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $response = $this->call($method, $uri, $data, $this->browsers[$browser] ?? [], [], ['HTTP_ACCEPT' => 'application/json']);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->browsers[$browser][$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    }
}
