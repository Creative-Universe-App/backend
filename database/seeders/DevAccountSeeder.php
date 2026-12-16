<?php

namespace Database\Seeders;

use App\Services\Development\PortalAccounts;
use Illuminate\Database\Seeder;

final class DevAccountSeeder extends Seeder
{
    public function run(PortalAccounts $accounts): void
    {
        $accounts->provision('admin');
    }
}
