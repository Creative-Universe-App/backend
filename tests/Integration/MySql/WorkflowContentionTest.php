<?php

namespace Tests\Integration\MySql;

use App\Services\Design\AcceptDesignBrief;
use App\Services\Design\PortalDesignBriefs;
use App\Services\Design\PortalDesignPlanning;
use App\Services\Design\PortalDesignRequestAccess;
use App\Services\Support\ClaimSupportTicket;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WorkflowContentionTest extends TestCase
{
    public function test_concurrent_mysql_workflows_keep_one_claim_and_one_brief_acceptance(): void
    {
        $database = getenv('CU_SOC_MYSQL_DATABASE');
        if ($database === false || $database === '') {
            $this->markTestSkipped('Set CU_SOC_MYSQL_DATABASE to an empty disposable MySQL database.');
        }
        $this->assertSame('testing', app()->environment());
        $this->assertMatchesRegularExpression('/^cu_soc_test_[a-z0-9_]+$/D', $database);
        $mysql = array_replace(config('database.connections.mysql'), ['url' => null, 'database' => $database]);
        config(['database.connections.soc_a' => $mysql, 'database.connections.soc_b' => $mysql]);

        $first = DB::connection('soc_a');
        $second = DB::connection('soc_b');
        try {
            $this->assertNotSame($first->getPdo(), $second->getPdo());
            $this->assertSame($database, $first->selectOne('SELECT DATABASE() AS name')->name);
            $this->assertSame($database, $second->selectOne('SELECT DATABASE() AS name')->name);
            $this->assertSame([], $first->select('SHOW TABLES'));
            $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::setDefaultConnection('soc_a');
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'soc_a', '--force' => true]), Artisan::output());

            $reporter = $first->table('users')->insertGetId(['name' => 'Synthetic reporter']);
            $assignee = $first->table('users')->insertGetId(['name' => 'Synthetic assignee']);
            $other = $first->table('users')->insertGetId(['name' => 'Synthetic competitor']);
            $ticket = $first->table('support_tickets')->insertGetId([
                'reporter_user_id' => $reporter, 'key' => (string) Str::uuid(),
                'module' => 'account', 'summary' => 'Synthetic ticket', 'description' => 'Synthetic detail',
            ]);
            $claim = fn (int $actor) => app(ClaimSupportTicket::class)->claim($ticket, $actor);

            $this->assertThrows(function () use ($claim, $assignee): void {
                DB::transaction(function () use ($claim, $assignee): never {
                    $claim($assignee);
                    throw new RuntimeException('Synthetic failure after recording the claim.');
                });
            }, RuntimeException::class, 'Synthetic failure after recording the claim.');
            $this->assertNull($first->table('support_tickets')->where('id', $ticket)->value('assignee_user_id'));
            foreach (['support_events', 'conversations', 'conversation_members', 'notifications', 'notification_recipients', 'notification_broadcast_deliveries'] as $table) {
                $this->assertSame(0, $first->table($table)->count(), $table);
            }

            $first->beginTransaction();
            [$conversation, $created] = $claim($assignee);
            $this->assertTrue($created);
            $this->assertBlockedOnSecondConnection(fn () => $claim($other));
            $first->commit();
            $this->assertThrows(fn () => DB::transaction(fn () => $claim($other)), fn (HttpException $error) => $error->getStatusCode() === 409);
            $this->assertSame([$conversation, false], DB::transaction(fn () => $claim($assignee)));
            $this->assertSame($assignee, $second->table('support_tickets')->where('id', $ticket)->value('assignee_user_id'));
            $this->assertSame(1, $second->table('conversations')->where('type', 'support')->count());
            $this->assertSame(1, $second->table('support_events')->count());
            $this->assertSame(1, $second->table('notifications')->where('type', 'support_updated')->count());

            DB::setDefaultConnection('soc_a');
            $design = $this->pendingDesign($reporter, $assignee);
            $accept = function () use ($design, $assignee): bool {
                app(PortalDesignPlanning::class)->lockDesigner($assignee);
                $request = app(PortalDesignRequestAccess::class)->task($design, lock: true);

                return app(AcceptDesignBrief::class)->accept($design, $request, 1);
            };

            $first->beginTransaction();
            $this->assertTrue($accept());
            $this->assertBlockedOnSecondConnection($accept);
            $first->commit();
            $this->assertFalse(DB::transaction($accept));
            $this->assertSame(1, $second->table('conversations')->where('type', 'design')->count());
            $this->assertSame(60, (int) $second->table('design_request_allocations')->where('design_request_id', $design)->sum('minutes'));
            $this->assertSame(1, $second->table('design_request_events')->where('design_request_id', $design)->where('kind', 'accepted')->count());
            $this->assertSame(1, $second->table('notifications')->where('type', 'design_brief_accepted')->count());
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack(0);
            }
            DB::setDefaultConnection('sqlite');
            DB::purge('soc_a');
            DB::purge('soc_b');
        }
    }

    private function assertBlockedOnSecondConnection(callable $operation): void
    {
        DB::setDefaultConnection('soc_b');
        $this->assertThrows(fn () => DB::transaction($operation), fn (QueryException $error) => (int) $error->errorInfo[1] === 1205);
    }

    private function pendingDesign(int $owner, int $designer): int
    {
        $department = DB::table('departments')->insertGetId(['code' => 'creative', 'name' => 'Creative']);
        DB::table('users')->where('id', $designer)->update(['department_id' => $department]);
        DB::table('auth_identities')->insert([
            ['user_id' => $designer, 'username' => 'synthetic-designer', 'provider' => 'doran', 'provider_subject' => 'sandbox:synthetic-designer'],
            ['user_id' => $owner, 'username' => 'synthetic-owner', 'provider' => 'doran', 'provider_subject' => 'sandbox:synthetic-owner'],
        ]);
        DB::table('user_roles')->insert([
            ['user_id' => $designer, 'role' => 'creative_designer', 'access_enabled' => true],
            ['user_id' => $owner, 'role' => 'member', 'access_enabled' => true],
        ]);
        DB::table('onboarding_states')->insert([
            ['user_id' => $designer, 'status' => 'completed', 'submitted_at' => now(), 'completed_at' => now()],
            ['user_id' => $owner, 'status' => 'completed', 'submitted_at' => now(), 'completed_at' => now()],
        ]);
        DB::table('creative_memberships')->insert(['user_id' => $designer, 'role' => 'creative_designer', 'started_at' => now()]);
        config(['app.development_design_calendar' => ['holidays' => [], 'categories' => [
            'synthetic' => ['minutes' => 60, 'quadrant' => 1, 'revisions' => 1, 'designers' => [$designer]],
        ]]]);

        return DB::transaction(function () use ($owner, $designer): int {
            $draft = [
                'user_id' => $owner, 'designer_id' => $designer, 'category_code' => 'synthetic', 'mode' => 'auto', 'requested_date' => null,
                'title' => 'Synthetic brief', 'brief' => 'Synthetic detail', 'reference_links' => null, 'stage' => 'review',
                'create_key' => (string) Str::uuid(), 'initial_fingerprint' => str_repeat('a', 64),
            ];
            $draft['id'] = DB::table('design_request_drafts')->insertGetId($draft);

            return app(PortalDesignBriefs::class)->newRequest((object) $draft, $owner);
        });
    }
}
