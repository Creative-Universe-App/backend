<?php

namespace Tests\Feature\Fixtures\Forms;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FormTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/forms';

    private array $draft = ['title' => 'Fixture survey', 'allow_edit' => true, 'sections' => [
        ['questions' => [['key' => 'choice', 'label' => 'Continue?', 'type' => 'choice', 'options' => ['yes', 'no'], 'required' => true]], 'branch' => ['question' => 'choice', 'option' => 'no', 'target' => 2]],
        ['questions' => [['key' => 'detail', 'label' => 'Explain', 'type' => 'text', 'required' => true]]],
        ['questions' => [['key' => 'rating', 'label' => 'Score', 'type' => 'integer', 'required' => true]]],
    ]];

    public function test_preview_isolated_from_publication_and_responses(): void
    {
        $owner = $this->account('member');
        config(['app.local_portal_fixture' => true, 'app.form_fixture' => ['create' => [$owner]]]);
        $id = $this->asAccount($owner)->postJson(self::URL, $this->draft)->assertCreated()->json('id');
        $this->postJson(self::URL."/$id/preview", ['answers' => ['choice' => 'no', 'rating' => 2]])->assertOk()->assertJsonPath('visible', ['choice', 'rating']);
        $this->postJson(self::URL."/$id/preview", ['answers' => ['choice' => 'yes', 'rating' => 2]])->assertUnprocessable();
        $this->getJson(self::URL."/$id/fill")->assertNotFound();
        $this->assertDatabaseCount('fixture_form_responses', 0);
    }

    public function test_publication_versions_are_immutable_and_close_blocks_fill(): void
    {
        $owner = $this->account('member');
        $publisher = $this->account('member');
        config(['app.local_portal_fixture' => true, 'app.form_fixture' => ['create' => [$owner]]]);
        $id = $this->asAccount($owner)->postJson(self::URL, $this->draft)->assertCreated()->json('id');
        config(["app.form_fixture.forms.$id.publish" => [$publisher]]);
        $url = self::URL."/$id";
        $this->postJson("$url/publish")->assertForbidden();
        $this->asAccount($publisher)->postJson("$url/publish")->assertCreated()->assertJsonPath('version', 1);
        $this->asAccount($owner)->patchJson("$url/draft", array_replace($this->draft, ['title' => 'Updated']))->assertOk();
        $this->getJson("$url/fill")->assertOk()->assertJsonPath('definition.title', 'Fixture survey');
        $this->asAccount($publisher)->postJson("$url/publish")->assertCreated()->assertJsonPath('version', 2);
        $this->getJson("$url/fill")->assertOk()->assertJsonPath('definition.title', 'Updated');
        $this->assertStringContainsString('Fixture survey', DB::table('fixture_form_versions')->where('version', 1)->value('definition'));
        $this->postJson("$url/close")->assertNoContent();
        $this->getJson("$url/fill")->assertNotFound();
    }

    public function test_response_is_unique_across_versions_and_edits_use_original_definition(): void
    {
        [$url, $owner] = $this->published();
        $respondent = $this->account('member');
        $other = $this->account('member');
        $entry = ['version' => 1, 'answers' => ['choice' => 'no', 'rating' => 2]];
        $this->flushSession();
        $this->postJson("$url/responses", $entry)->assertUnauthorized();
        $id = $this->asAccount($respondent)->postJson("$url/responses", $entry)->assertCreated()->json('id');
        $this->postJson("$url/responses", $entry)->assertOk()->assertJsonPath('id', $id)->assertJsonPath('version', 1);
        $updated = $this->draft;
        $updated['sections'][2]['questions'][0]['type'] = 'text';
        $this->asAccount($owner)->patchJson("$url/draft", $updated)->assertOk();
        $this->postJson("$url/publish")->assertCreated();
        $this->asAccount($respondent)->postJson("$url/responses", $entry)->assertOk()->assertJsonPath('id', $id);
        $this->postJson("$url/responses", ['version' => 2, 'answers' => ['choice' => 'no', 'rating' => 'new']])->assertConflict();
        $this->asAccount($other)->patchJson("$url/responses/$id", ['answers' => ['choice' => 'no', 'rating' => 9]])->assertNotFound();
        $this->asAccount($respondent)->patchJson("$url/responses/$id", ['answers' => ['choice' => 'no', 'rating' => 'new']])->assertUnprocessable();
        $this->patchJson("$url/responses/$id", ['answers' => ['choice' => 'no', 'rating' => 3]])->assertOk()->assertJsonPath('id', $id)->assertJsonPath('version', 1);
        $this->assertDatabaseCount('fixture_form_responses', 1);
        $this->assertDatabaseHas('fixture_form_responses', ['id' => $id, 'version' => 1, 'answers' => '{"choice":"no","rating":3}']);
    }

    public function test_response_read_and_csv_export_require_separate_form_grants(): void
    {
        [$url, $owner, $form] = $this->published();
        $reader = $this->account('member');
        $exporter = $this->account('member');
        $respondent = $this->account('member');
        config(["app.form_fixture.forms.$form.read" => [$reader], "app.form_fixture.forms.$form.export" => [$exporter]]);
        $this->asAccount($respondent)->postJson("$url/responses", ['version' => 1, 'answers' => ['choice' => 'yes', 'detail' => '=1+1', 'rating' => 2]])->assertCreated();
        $this->getJson("$url/responses")->assertForbidden();
        $this->getJson("$url/export")->assertForbidden();
        $this->asAccount($owner)->getJson("$url/export")->assertForbidden();
        $this->asAccount($reader)->getJson("$url/responses?version=2")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$url/responses?version=1")->assertOk()->assertJsonPath('data.0.answers.detail', '=1+1')->assertJsonMissingPath('data.0.account_id');
        $this->getJson("$url/export")->assertForbidden();
        $this->asAccount($exporter)->getJson("$url/responses")->assertForbidden();
        $csv = $this->get("$url/export")->assertOk()->assertDownload('form-responses.csv')->streamedContent();
        $this->assertStringContainsString('id,version,answers_json', $csv);
        $this->assertStringContainsString('=1+1', $csv);
    }

    public function test_draft_preview_definition_is_restricted_to_editors(): void
    {
        [$url, $owner, $form] = $this->published();
        $editor = $this->account('member');
        $respondent = $this->account('member');
        config(["app.form_fixture.forms.$form.draft" => [$editor]]);
        $this->asAccount($respondent)->getJson("$url/preview")->assertForbidden();
        $this->asAccount($editor)->getJson("$url/preview")->assertOk()->assertJsonPath('title', 'Fixture survey');
        $this->getJson("$url/export")->assertForbidden();
        $this->postJson("$url/publish")->assertForbidden();
        $this->asAccount($owner)->getJson("$url/preview")->assertOk();
        $this->assertDatabaseCount('fixture_form_responses', 0);
    }

    public function test_unapproved_definition_settings_fail_closed(): void
    {
        $owner = $this->account('member');
        config(['app.local_portal_fixture' => true]);
        $this->asAccount($owner)->postJson(self::URL, $this->draft)->assertNotFound();
        config(['app.form_fixture' => ['create' => [$owner]]]);
        $this->postJson(self::URL, $this->draft + ['mode' => 'public'])->assertUnprocessable();
        $this->postJson(self::URL, $this->draft + ['public' => true])->assertUnprocessable();
        $broken = $this->draft;
        $broken['sections'][0]['branch']['target'] = 0;
        $this->postJson(self::URL, $broken)->assertUnprocessable();
        $this->assertDatabaseCount('fixture_forms', 0);
    }

    public function test_response_cannot_be_edited_when_original_version_disables_edits(): void
    {
        [$url, $owner] = $this->published(['allow_edit' => false]);
        $entry = ['version' => 1, 'answers' => ['choice' => 'no', 'rating' => 2]];
        $id = $this->postJson("$url/responses", $entry)->assertCreated()->json('id');
        $this->asAccount($owner)->patchJson("$url/draft", $this->draft)->assertOk();
        $this->postJson("$url/publish")->assertCreated();
        $this->patchJson("$url/responses/$id", $entry)->assertForbidden();
        $this->assertDatabaseHas('fixture_form_responses', ['id' => $id, 'version' => 1]);
    }

    public function test_response_reader_can_recover_historical_question_context(): void
    {
        [$url, $owner, $form] = $this->published();
        $reader = $this->account('member');
        config(["app.form_fixture.forms.$form.read" => [$reader]]);
        $this->patchJson("$url/draft", array_replace($this->draft, ['title' => 'Version 2']))->assertOk();
        $this->postJson("$url/publish")->assertCreated();
        $this->getJson("$url/versions/1")->assertForbidden();
        $this->asAccount($reader)->getJson("$url/versions/1")->assertOk()->assertJsonPath('definition.title', 'Fixture survey');
        $this->getJson("$url/versions/3")->assertNotFound();
    }

    private function published(array $overrides = []): array
    {
        $owner = $this->account('member');
        config(['app.local_portal_fixture' => true, 'app.form_fixture' => ['create' => [$owner]]]);
        $id = $this->asAccount($owner)->postJson(self::URL, array_replace($this->draft, $overrides))->assertCreated()->json('id');
        config(["app.form_fixture.forms.$id.publish" => [$owner]]);
        $url = self::URL."/$id";
        $this->postJson("$url/publish")->assertCreated();

        return [$url, $owner, $id];
    }

    private function account(string $role): int
    {
        $id = DB::table('users')->insertGetId(['name' => 'Synthetic form account']);
        DB::table('auth_identities')->insert(['user_id' => $id, 'provider' => 'doran', 'provider_subject' => 'form-'.$id, 'username' => 'form-'.$id]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role' => $role, 'access_enabled' => true]);
        DB::table('onboarding_states')->insert(['user_id' => $id, 'status' => 'completed', 'session_generation' => 1, 'submitted_at' => now()]);

        return $id;
    }

    private function asAccount(int $id): self
    {
        return $this->withSession(['doran_fixture_candidate_id' => $id, 'doran_fixture_generation' => 1]);
    }
}
