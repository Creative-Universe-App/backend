<?php

namespace Tests\Feature\Portal\Forms;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\InteractsWithDevelopmentPortal;

class FormWorkflowTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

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
}
