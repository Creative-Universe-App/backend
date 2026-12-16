<?php

namespace Tests\Feature\Portal\Account;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class AccountMigrationLifecycleTest extends TestCase
{
    private const MIGRATION = '2026_12_05_090100_create_account_identity_schema';

    protected function setUp(): void
    {
        parent::setUp();

        DB::purge('sqlite');
        $this->assertSame('sqlite', DB::getDefaultConnection());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));

        $paths = array_map(fn ($file) => 'database/migrations/'.basename($file), glob(database_path('migrations/*.php')));
        $baseline = array_values(array_filter($paths, fn ($path) => strcmp(basename($path, '.php'), self::MIGRATION) < 0));
        $this->artisan('migrate', ['--path' => $baseline])->assertSuccessful();
    }

    public function test_upgrade_and_rollback_preserve_existing_catalog(): void
    {
        DB::table('departments')->insert(['code' => 'fixture-preserved', 'name' => 'Fixture']);
        $this->assertTrue(Schema::hasColumn('users', 'password'));

        $this->upgrade();
        $this->assertTrue(Schema::hasTable('auth_identities'));
        $this->assertFalse(Schema::hasColumn('users', 'password'));

        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('auth_identities'));
        $this->assertFalse(Schema::hasColumn('users', 'department_id'));
        DB::table('users')->insert(['name' => 'Synthetic Starter', 'email' => 'starter@example.test', 'password' => 'synthetic-only']);
        $this->assertDatabaseHas('departments', ['code' => 'fixture-preserved']);
        $this->assertDatabaseMissing('migrations', ['migration' => self::MIGRATION]);
    }

    public function test_upgrade_refuses_to_discard_existing_starter_credentials(): void
    {
        DB::table('users')->insert(['name' => 'Synthetic Starter', 'email' => 'starter@example.test', 'password' => 'synthetic-only']);

        try {
            $this->upgrade();
            $this->fail('Expected the account migration to stop before altering schema.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('requires an empty users table', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', ['email' => 'starter@example.test', 'password' => 'synthetic-only']);
        $this->assertFalse(Schema::hasTable('auth_identities'));
    }

    public function test_rollback_refuses_to_discard_existing_profiles(): void
    {
        $this->upgrade();
        $id = DB::table('users')->insertGetId([]);

        try {
            $this->artisan('migrate:rollback', ['--step' => 1])->run();
            $this->fail('Expected the account rollback to stop before altering schema.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('requires an empty users table', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', ['id' => $id]);
        $this->assertTrue(Schema::hasTable('auth_identities'));
    }

    private function upgrade(): void
    {
        $this->artisan('migrate', ['--path' => ['database/migrations/'.self::MIGRATION.'.php']])->assertSuccessful();
    }
}
