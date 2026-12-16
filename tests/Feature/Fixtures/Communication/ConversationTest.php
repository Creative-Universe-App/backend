<?php

namespace Tests\Feature\Fixtures\Communication;

use App\Events\FixtureInboxChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

class ConversationTest extends TestCase
{
    use RefreshDatabase;

    public function test_message_retry_delivers_once_to_current_recipients_and_rechecks_destination(): void
    {
        Event::fake([FixtureInboxChanged::class]);
        $url = '/api/communication/conversations/1/messages';
        $this->getJson($url)->assertNotFound();
        config(['app.local_portal_fixture' => true]);
        $this->getJson($url)->assertUnauthorized();
        $sender = $this->member();
        $recipient = $this->member();
        $secondRecipient = $this->member();
        $inactive = $this->member(false);
        $pending = $this->member();
        DB::table('onboarding_states')->where('user_id', $pending)->update(['status' => 'pending']);
        $outsider = $this->member();
        $this->conversation(1, [$sender, $recipient, $secondRecipient, $inactive, $pending]);
        $this->actingAsMember($sender);
        $payload = ['key' => 'send-1', 'body' => 'Synthetic message'];
        $id = $this->postJson($url, $payload)->assertCreated()->json('id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('id', $id);
        $this->postJson($url, array_replace($payload, ['body' => 'Different']))->assertConflict();
        $this->assertDatabaseCount('fixture_messages', 1);
        $this->assertSame([$recipient, $secondRecipient], DB::table('fixture_message_notifications')->orderBy('recipient_id')->pluck('recipient_id')->all());
        Event::assertDispatchedTimes(FixtureInboxChanged::class, 2);
        Event::assertDispatched(FixtureInboxChanged::class, fn ($event) => $event->recipientId === $recipient);
        Event::assertDispatched(FixtureInboxChanged::class, fn ($event) => $event->recipientId === $secondRecipient);
        $this->getJson('/api/communication/inbox')->assertExactJson([]);
        $this->actingAsMember($recipient);
        $destination = $this->getJson('/api/communication/inbox')->assertOk()->assertJsonCount(1)->json('0.destination');
        $this->assertSame($url, $destination);
        $this->getJson($destination)->assertOk()->assertJsonPath('0.id', $id);
        $this->actingAsMember($outsider);
        $this->getJson('/api/communication/inbox')->assertExactJson([]);
        $this->getJson($destination)->assertNotFound();
        $this->postJson($url, $payload)->assertNotFound();
        $this->actingAsMember($recipient);
        DB::table('fixture_conversation_members')->where('user_id', $recipient)->delete();
        $this->getJson($destination)->assertNotFound();
    }

    public function test_attachments_and_replies_stay_inside_their_authorized_conversation(): void
    {
        config(['app.local_portal_fixture' => true]);
        $sender = $this->member();
        $recipient = $this->member();
        $outsider = $this->member();
        $this->conversation(1, [$sender, $recipient]);
        $this->conversation(2, [$sender, $outsider]);
        $this->actingAsMember($sender);
        $url = '/api/communication/conversations/1/messages';
        $second = '/api/communication/conversations/2/messages';
        $contents = 'Synthetic attachment';
        $payload = ['key' => 'file-1', 'body' => 'See attachment'];
        $headers = ['Accept' => 'application/json'];
        $id = $this->post($url, $payload + ['attachment' => UploadedFile::fake()->createWithContent('sample.txt', $contents)], $headers)
            ->assertCreated()->json('id');
        $this->post($url, $payload + ['attachment' => UploadedFile::fake()->createWithContent('sample.txt', $contents)], $headers)->assertOk();
        $this->postJson($url, $payload)->assertConflict();
        $png = UploadedFile::fake()->createWithContent('image.txt', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a7XcAAAAASUVORK5CYII='));
        $disguised = new UploadedFile($png->getPathname(), 'image.txt', 'text/plain', UPLOAD_ERR_OK, true);
        $this->post($url, ['key' => 'invalid', 'body' => 'Invalid', 'attachment' => $disguised], $headers)->assertUnprocessable();
        $this->postJson($second, ['key' => 'reply', 'body' => 'Cross-room reply', 'reply_to' => $id])->assertUnprocessable();
        $reply = $this->postJson($url, ['key' => 'reply', 'body' => 'In-room reply', 'reply_to' => $id])->assertCreated()->json('id');
        $this->actingAsMember($recipient);
        $download = $url.'/'.$id.'/attachment';
        $this->getJson($url)->assertOk()->assertJsonPath('0.id', $reply)->assertJsonPath('0.reply_to', $id)
            ->assertJsonPath('1.attachment_url', $download)->assertJsonMissingPath('1.encoded_contents');
        $response = $this->get($download)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="attachment.txt"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($contents, $response->getContent());
        $this->actingAsMember($outsider);
        $this->get($download)->assertNotFound();
        $this->get($second.'/'.$id.'/attachment')->assertNotFound();
        $this->actingAsMember($recipient);
        DB::table('user_roles')->where('user_id', $recipient)->update(['access_enabled' => false]);
        $this->getJson($download)->assertUnauthorized();
        $this->assertDatabaseCount('fixture_messages', 2);
    }

    public function test_signal_failure_keeps_the_message_and_inbox_readable(): void
    {
        config(['app.local_portal_fixture' => true]);
        Exceptions::fake();
        $sender = $this->member();
        $recipient = $this->member();
        $this->conversation(1, [$sender, $recipient]);
        Event::listen(FixtureInboxChanged::class, static function (): void {
            throw new RuntimeException('Synthetic signal failure');
        });
        $this->actingAsMember($sender);
        $url = '/api/communication/conversations/1/messages';
        $payload = ['key' => 'signal-failure', 'body' => 'Persist before signaling'];
        $id = $this->postJson($url, $payload)->assertCreated()->json('id');
        Exceptions::assertReported(RuntimeException::class);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('id', $id);

        $this->actingAsMember($recipient);
        $this->getJson('/api/communication/inbox')->assertOk()->assertJsonCount(1)->assertJsonPath('0.destination', $url);
        $this->getJson($url)->assertOk()->assertJsonPath('0.id', $id);
    }

    private function member(bool $enabled = true): int
    {
        $id = DB::table('users')->insertGetId(['name' => 'Synthetic account']);
        DB::table('auth_identities')->insert(['user_id' => $id, 'provider' => 'doran', 'provider_subject' => 'fixture-'.$id, 'username' => 'fixture-'.$id]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => 'member', 'access_enabled' => $enabled]);
        DB::table('onboarding_states')->insert(['user_id' => $id, 'status' => 'completed', 'session_generation' => 1, 'submitted_at' => now()]);

        return $id;
    }

    private function actingAsMember(int $id): void
    {
        $this->withSession(['doran_fixture_candidate_id' => $id, 'doran_fixture_generation' => 1]);
    }

    private function conversation(int $id, array $members): void
    {
        DB::table('fixture_conversations')->insert(['id' => $id]);
        foreach ($members as $member) {
            DB::table('fixture_conversation_members')->insert(['conversation_id' => $id, 'user_id' => $member]);
        }
    }
}
