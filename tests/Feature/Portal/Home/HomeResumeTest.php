<?php

namespace Tests\Feature\Portal\Home;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithDevelopmentPortal;
use Tests\TestCase;

class HomeResumeTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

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
}
