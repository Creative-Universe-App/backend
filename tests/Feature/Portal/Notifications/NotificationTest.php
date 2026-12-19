<?php

namespace Tests\Feature\Portal\Notifications;

use App\Services\Notifications\PortalNotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\Support\InteractsWithDevelopmentPortal;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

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
        $this->requestFrom('manager', 'POST', "$inbox/$spvApproval/dismiss")->assertNotFound();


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
        $this->requestFrom('manager', 'POST', "$inbox/$notice/read", ['read' => false])->assertNoContent();
        $this->requestFrom('manager', 'GET', $inbox)->assertOk()->assertJsonPath('unread_count', 1);
        $this->requestFrom('manager', 'POST', "$inbox/$notice/dismiss")->assertNoContent();
        $this->requestFrom('manager', 'POST', "$inbox/$notice/dismiss")->assertNoContent();
        $this->requestFrom('manager', 'GET', $inbox)->assertOk()
            ->assertJsonPath('unread_count', 0)->assertJsonPath('notifications.total', 1);
        $this->requestFrom('manager', 'POST', "$inbox/$notice/read", ['read' => false])->assertNotFound();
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
}
