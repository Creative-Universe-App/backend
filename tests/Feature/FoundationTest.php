<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_check_is_available(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_native_migrations_and_sanctum_are_available_in_the_test_database(): void
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $user = User::factory()->create();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertTrue(Schema::hasTable('personal_access_tokens'));
        $this->assertNotNull(app('router')->getRoutes()->getByName('sanctum.csrf-cookie'));
    }
}
