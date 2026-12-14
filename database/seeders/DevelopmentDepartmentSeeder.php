<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DevelopmentDepartmentSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::connection()->getDriverName() !== 'sqlite') {
            throw new \RuntimeException('The temporary department catalog is only for local SQLite development.');
        }

        DB::table('departments')->insertOrIgnore([
            ['code' => 'creative', 'name' => 'Creative', 'is_active' => true],
            ['code' => 'marketing', 'name' => 'Marketing', 'is_active' => true],
            ['code' => 'product-manager', 'name' => 'Product Manager', 'is_active' => true],
            ['code' => 'hrd', 'name' => 'HRD', 'is_active' => true],
        ]);
    }
}
