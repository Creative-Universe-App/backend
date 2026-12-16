<?php

namespace Tests\Feature\Portal\Account;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_fresh_schema_accepts_profiles_before_onboarding(): void
    {
        $id = DB::table('users')->insertGetId([]);

        $this->assertDatabaseHas('users', [
            'id' => $id, 'name' => null, 'email' => null, 'department_id' => null,
            'whatsapp_number' => null, 'profile_picture_key' => null, 'last_login_at' => null,
        ]);
        $this->assertFalse(Schema::hasColumn('users', 'password'));
    }

    public function test_same_subject_can_exist_at_different_providers(): void
    {
        $externalId = DB::table('users')->insertGetId([]);
        $localId = DB::table('users')->insertGetId([]);
        $hash = password_hash('synthetic-test-only', PASSWORD_BCRYPT, ['cost' => 4]);
        DB::table('auth_identities')->insert([
            ['user_id' => $externalId, 'provider' => 'doran', 'provider_subject' => 'synthetic-subject', 'username' => 'fixture', 'password_hash' => null],
            ['user_id' => $localId, 'provider' => 'local', 'provider_subject' => 'synthetic-subject', 'username' => 'fixture', 'password_hash' => $hash],
        ]);

        $this->assertDatabaseHas('auth_identities', ['provider' => 'doran', 'user_id' => $externalId, 'password_hash' => null]);
        $this->assertDatabaseHas('auth_identities', ['provider' => 'local', 'user_id' => $localId, 'password_hash' => $hash]);
    }

    #[DataProvider('invalidIdentities')]
    public function test_identity_constraints_reject_invalid_rows(array $overrides, string $constraint): void
    {
        $identity = [
            'user_id' => DB::table('users')->insertGetId([]), 'provider' => 'doran',
            'provider_subject' => 'synthetic-subject', 'username' => 'fixture',
        ];
        DB::table('auth_identities')->insert($identity);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage($constraint);
        DB::table('auth_identities')->insert($overrides + $identity);
    }

    public static function invalidIdentities(): array
    {
        return [
            'duplicate stable identity' => [['username' => 'renamed'], 'UNIQUE constraint failed'],
            'orphan identity' => [['user_id' => -1, 'provider_subject' => 'orphan'], 'FOREIGN KEY constraint failed'],
            'external credential' => [['provider_subject' => 'external', 'password_hash' => 'not-allowed'], 'auth_identities_credentials_check'],
            'missing local credential' => [['provider' => 'local'], 'auth_identities_credentials_check'],
            'unknown provider' => [['provider' => 'unknown'], 'auth_identities_credentials_check'],
            'blank subject' => [['provider_subject' => ' '], 'auth_identities_subject_check'],
        ];
    }

    public function test_unknown_department_is_rejected(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        DB::table('users')->insert(['department_id' => -1]);
    }
}
