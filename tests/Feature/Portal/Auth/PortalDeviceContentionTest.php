<?php

namespace Tests\Feature\Portal\Auth;

use App\Services\Development\AdminIdentity;
use App\Services\Portal\DeviceSessionRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PortalDeviceContentionTest extends TestCase
{
    public function test_password_change_and_login_reservation_serialize_on_separate_connections(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $scratch = sys_get_temp_dir();
        $file = tempnam($scratch, 'cu-be21-');
        $this->assertIsString($file);
        $this->assertSame(realpath($scratch), realpath(dirname($file)));

        try {
            $config = array_replace(config('database.connections.sqlite'), [
                'url' => null, 'database' => $file, 'busy_timeout' => 1, 'foreign_key_constraints' => true,
            ]);
            config(['database.connections.portal_a' => $config, 'database.connections.portal_b' => $config]);
            DB::setDefaultConnection('portal_a');
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'portal_a']));
            $a = DB::connection('portal_a');
            $b = DB::connection('portal_b');
            $this->assertNotSame($a->getPdo(), $b->getPdo());
            $this->assertSame($a->selectOne('PRAGMA database_list')->file, $b->selectOne('PRAGMA database_list')->file);
            $user = $a->table('users')->insertGetId(['name' => 'synthetic']);
            $a->table('user_roles')->insert(['user_id' => $user, 'role' => 'admin', 'access_enabled' => true]);
            $identity = $a->table('auth_identities')->insertGetId([
                'user_id' => $user, 'provider' => 'local', 'provider_subject' => 'dev-admin:synthetic',
                'username' => 'synthetic', 'password_hash' => Hash::make('old-synthetic-password'),
            ]);
            $devices = app(DeviceSessionRegistry::class);
            $credentials = app(AdminIdentity::class);
            $observed = $a->table('auth_identities')->where('id', $identity)->value('password_hash');
            $caller = $devices->reserve($user, 'caller', 'Synthetic caller', null, [$identity, $observed]);
            $this->assertNotNull($caller);

            DB::setDefaultConnection('portal_b');
            $credentials->changePassword($user, $caller, 'old-synthetic-password', 'new-synthetic-password');
            DB::setDefaultConnection('portal_a');
            try {
                $devices->reserve($user, 'stale-token', 'Synthetic stale browser', null, [$identity, $observed]);
                $this->fail('A stale credential reserved a device after a password change.');
            } catch (HttpException $exception) {
                $this->assertSame(401, $exception->getStatusCode());
            }
            $this->assertNull($devices->touch($user, 'caller'));
            $this->assertSame(1, $a->table('account_device_sessions')->count());

            $observed = $a->table('auth_identities')->where('id', $identity)->value('password_hash');
            $caller = $devices->reserve($user, 'second-caller', 'Synthetic caller', null, [$identity, $observed]);
            $this->assertNotNull($caller);
            $a->beginTransaction();
            $this->assertNotNull($devices->reserve($user, 'concurrent-login', 'Synthetic other browser', null, [$identity, $observed]));
            DB::setDefaultConnection('portal_b');
            try {
                $credentials->changePassword($user, $caller, 'new-synthetic-password', 'final-synthetic-password');
                $this->fail('Password change committed while a competing writer held the SQLite lock.');
            } catch (QueryException $exception) {
                $this->assertSame(5, (int) $exception->errorInfo[1]); // SQLITE_BUSY
            } finally {
                $a->commit();
            }

            $credentials->changePassword($user, $caller, 'new-synthetic-password', 'final-synthetic-password');
            $this->assertTrue(Hash::check('final-synthetic-password', $a->table('auth_identities')->where('id', $identity)->value('password_hash')));
            $this->assertNull($devices->touch($user, 'second-caller'));
            $this->assertNull($devices->touch($user, 'concurrent-login'));
            $this->assertSame(0, $a->table('account_device_sessions')->whereNotNull('slot')->count());
            $this->assertSame(2, $a->table('auth_audit_events')->where('user_id', $user)->where('reason_code', 'dev_password_changed')->count());
        } finally {
            DB::setDefaultConnection('sqlite');
            DB::purge('portal_a');
            DB::purge('portal_b');
            unlink($file);
        }
    }

    public function test_overlapping_writers_cannot_allocate_a_fifth_slot_or_replace_a_revoked_device(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $scratch = sys_get_temp_dir();
        $file = tempnam($scratch, 'cu-be04-');
        $this->assertIsString($file);
        $this->assertSame(realpath($scratch), realpath(dirname($file)));

        try {
            $config = array_replace(config('database.connections.sqlite'), [
                'url' => null, 'database' => $file, 'busy_timeout' => 1, 'foreign_key_constraints' => true,
            ]);
            config(['database.connections.portal_a' => $config, 'database.connections.portal_b' => $config]);
            DB::setDefaultConnection('portal_a');
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'portal_a']));
            $a = DB::connection('portal_a');
            $b = DB::connection('portal_b');
            $this->assertNotSame($a->getPdo(), $b->getPdo());
            $this->assertSame($a->selectOne('PRAGMA database_list')->file, $b->selectOne('PRAGMA database_list')->file);
            $this->assertSame(1, (int) $b->selectOne('PRAGMA foreign_keys')->foreign_keys);
            $user = $a->table('users')->insertGetId(['name' => 'fixture']);
            $a->table('user_roles')->insert(['user_id' => $user, 'role' => 'admin', 'access_enabled' => true]);
            $service = app(DeviceSessionRegistry::class);
            $first = $service->reserve($user, 'first', 'fixture', null);
            $service->reserve($user, 'second', 'fixture', null);
            $service->reserve($user, 'third', 'fixture', null);

            $a->beginTransaction();
            $this->assertNotNull($service->reserve($user, 'fourth', 'fixture', null));
            DB::setDefaultConnection('portal_b');
            try {
                $service->reserve($user, 'fifth', 'fixture', null);
                $this->fail('An overlapping writer acquired a slot before the first transaction committed.');
            } catch (QueryException $exception) {
                $this->assertSame(5, (int) $exception->errorInfo[1]);
            }
            $a->commit();
            $this->assertNull($service->reserve($user, 'fifth', 'fixture', null));
            $this->assertCount(4, $service->devices($user));

            $a->beginTransaction();
            DB::setDefaultConnection('portal_a');
            $this->assertSame(1, $service->revoke($user, $first));
            DB::setDefaultConnection('portal_b');
            try {
                $service->reserve($user, 'replace', 'fixture', $first);
                $this->fail('Replacement bypassed an overlapping revoke.');
            } catch (QueryException $exception) {
                $this->assertSame(5, (int) $exception->errorInfo[1]);
            }
            $a->commit();
            try {
                $service->reserve($user, 'replace', 'fixture', $first);
                $this->fail('Replacement accepted a revoked target.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }
            $this->assertCount(3, $service->devices($user));
            $this->assertNotNull($service->reserve($user, 'fresh', 'fixture', null));
            $this->assertCount(4, $service->devices($user));
        } finally {
            DB::setDefaultConnection('sqlite');
            DB::purge('portal_a');
            DB::purge('portal_b');
            unlink($file);
        }
    }
}
