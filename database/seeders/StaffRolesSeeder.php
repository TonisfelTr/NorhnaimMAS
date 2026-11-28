<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class StaffRolesSeeder extends Seeder
{
    public function run(): void
    {
        Role::findOrCreate('nurses', 'web');
        Role::findOrCreate('laborant', 'web');
        Role::findOrCreate('registrar', 'web');
        Role::findOrCreate('clinic_admin', 'web');
    }
}
