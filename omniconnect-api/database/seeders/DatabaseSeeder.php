<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** Idempotent reference-data seeders (plans, catalogs, feature flags…). Safe to run on every deploy. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['CoreSeeder', 'GrowthSeeder'] as $seeder) {
            $class = __NAMESPACE__.'\\'.$seeder;
            if (class_exists($class)) {
                $this->call($class);
            }
        }
    }
}
