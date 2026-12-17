<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    /** No shared default credentials; create the first admin through local setup. */
    public function run(): void
    {
        // The first browser visit will offer a loopback-only admin setup flow.
    }
}
