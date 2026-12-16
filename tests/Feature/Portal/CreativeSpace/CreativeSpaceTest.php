<?php

namespace Tests\Feature\Portal\CreativeSpace;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Support\InteractsWithDevelopmentPortal;

class CreativeSpaceTest extends TestCase
{
    use InteractsWithDevelopmentPortal, RefreshDatabase;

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
}
