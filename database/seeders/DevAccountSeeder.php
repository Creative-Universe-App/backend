<?php

namespace Database\Seeders;

use App\Services\DevelopmentPortalAccounts;
use Illuminate\Database\Seeder;

final class DevAccountSeeder extends Seeder
{
    public function run(DevelopmentPortalAccounts $accounts): void
    {
        $accounts->provision('admin');
    }
}
