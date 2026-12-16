<?php

namespace Tests\Feature\Portal\Operations;

use App\Services\Portal\PortalDatabaseHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class PortalDatabaseHealthTest extends TestCase
{
    public function test_failed_probe_preserves_last_success_without_exception_details(): void
    {
        Storage::fake('local');
        $calls = 0;
        DB::shouldReceive('select')->with('SELECT 1')->twice()->andReturnUsing(function () use (&$calls) {
            if (++$calls === 2) {
                throw new RuntimeException('synthetic-sensitive-connection-detail');
            }

            return [];
        });
        $health = new PortalDatabaseHealth;
        $successful = $health->check(1);
        $this->travel(5)->minutes();
        $failed = $health->check(null);
        $this->assertSame('unavailable', $failed['status']);
        $this->assertSame($successful['checked_at'], $failed['last_success_at']);
        $this->assertNotSame($successful['checked_at'], $failed['checked_at']);
        $this->assertSame($failed, $health->latest());
        $this->assertStringNotContainsString('synthetic-sensitive', json_encode($failed));
    }
}
