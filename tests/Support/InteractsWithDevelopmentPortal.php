<?php

namespace Tests\Support;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

trait InteractsWithDevelopmentPortal
{
    private const PASSWORD = 'synthetic-portal-password';

    private array $browsers = [];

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
