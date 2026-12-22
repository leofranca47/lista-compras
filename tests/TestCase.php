<?php

namespace Tests;

use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Seed de roles (user/admin) apos o migrate:fresh do RefreshDatabase.
     */
    protected $seed = true;

    protected $seeder = RoleSeeder::class;
}
