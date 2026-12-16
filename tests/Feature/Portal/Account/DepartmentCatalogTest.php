<?php

namespace Tests\Feature\Portal\Account;

use Database\Seeders\DevelopmentDepartmentSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DepartmentCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_development_catalog_seed_preserves_existing_values_and_has_no_duplicates(): void
    {
        DB::table('departments')->insert(['code' => 'hrd', 'name' => 'Custom HRD', 'is_active' => false]);
        $this->seed(DevelopmentDepartmentSeeder::class);
        $this->seed(DevelopmentDepartmentSeeder::class);
        $this->assertDatabaseHas('departments', ['code' => 'creative', 'name' => 'Creative']);
        $this->assertDatabaseHas('departments', ['code' => 'marketing', 'name' => 'Marketing']);
        $this->assertDatabaseHas('departments', ['code' => 'product-manager', 'name' => 'Product Manager']);
        $this->assertDatabaseHas('departments', ['code' => 'hrd', 'name' => 'Custom HRD', 'is_active' => false]);
        $this->assertSame(4, DB::table('departments')->whereIn('code', ['creative', 'marketing', 'product-manager', 'hrd'])->count());
    }

    public function test_department_code_is_unique_even_if_display_name_changes(): void
    {
        DB::table('departments')->insert(['code' => 'fixture-creative', 'name' => 'Synthetic Creative']);
        DB::table('departments')->where('code', 'fixture-creative')->update(['name' => 'Renamed Fixture']);

        $this->assertDatabaseHas('departments', ['code' => 'fixture-creative', 'name' => 'Renamed Fixture']);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('departments')->insert(['code' => 'fixture-creative', 'name' => 'Duplicate Fixture']);
    }
}
