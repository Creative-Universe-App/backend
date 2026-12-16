<?php

namespace Tests\Feature\Fixtures\Support;

use App\Http\Controllers\Fixtures\Support\SupportController;
use App\Models\User;
use App\Services\Portal\DeviceSessionRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SupportContentionTest extends TestCase
{
    public function test_overlapping_sqlite_connections_do_not_claim_the_same_ticket(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $scratch = sys_get_temp_dir();
        $file = tempnam($scratch, 'cu-be09-');
        $this->assertIsString($file);
        $this->assertSame(realpath($scratch), realpath(dirname($file)));
        try {
            $sqlite = array_replace(config('database.connections.sqlite'), [
                'url' => null, 'database' => $file, 'busy_timeout' => 1, 'foreign_key_constraints' => true,
            ]);
            config(['database.connections.claim_a' => $sqlite, 'database.connections.claim_b' => $sqlite]);
            DB::setDefaultConnection('claim_a');
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'claim_a']));
            $a = DB::connection('claim_a');
            $b = DB::connection('claim_b');
            $this->assertNotSame($a->getPdo(), $b->getPdo());
            $this->assertSame($a->selectOne('PRAGMA database_list')->file, $b->selectOne('PRAGMA database_list')->file);
            $this->assertSame(1, (int) $b->selectOne('PRAGMA foreign_keys')->foreign_keys);
            $reporter = $a->table('users')->insertGetId(['name' => 'Synthetic reporter']);
            $ticket = $a->table('fixture_support_tickets')->insertGetId([
                'reporter_user_id' => $reporter, 'key' => '458022b4-f1d1-4fda-bb87-ec953805c61b',
                'module' => 'account', 'summary' => 'Fixture', 'description' => 'Synthetic detail',
            ]);
            $actors = [];
            foreach (['alpha', 'beta'] as $token) {
                $id = $a->table('users')->insertGetId(['name' => 'Synthetic '.$token]);
                $a->table('user_roles')->insert(['user_id' => $id, 'role' => 'admin', 'access_enabled' => true]);
                $this->assertNotNull(app(DeviceSessionRegistry::class)->reserve($id, $token, 'fixture', null));
                $actors[$token] = User::findOrFail($id);
            }
            $claim = function (string $token) use ($actors, $ticket) {
                Auth::guard('web')->setUser($actors[$token]);
                $session = app('session')->driver();
                $session->put('portal_device_token', $token);
                $request = Request::create('/fixture', 'POST');
                $request->setLaravelSession($session);

                return app(SupportController::class)->claim($request, $ticket);
            };
            $a->beginTransaction();
            $this->assertSame(200, $claim('alpha')->getStatusCode());
            DB::setDefaultConnection('claim_b');
            try {
                $claim('beta');
                $this->fail('Second connection claimed before the first committed.');
            } catch (QueryException $exception) {
                $this->assertSame(5, (int) $exception->errorInfo[1]);
            }
            $a->commit();
            try {
                $claim('beta');
                $this->fail('Second connection replaced the committed assignee.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertSame($actors['alpha']->id, $b->table('fixture_support_tickets')->value('assignee_user_id'));
            $this->assertSame(1, $b->table('fixture_conversations')->count());
            $this->assertSame(1, $b->table('fixture_support_events')->count());
        } finally {
            DB::setDefaultConnection('sqlite');
            DB::purge('claim_a');
            DB::purge('claim_b');
            unlink($file);
        }
    }
}
