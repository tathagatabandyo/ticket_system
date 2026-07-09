<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $userRole = Role::query()->firstOrCreate(
            ['slug' => 'user'],
            ['name' => 'User'],
        );

        User::factory()->create([
            'role_id' => $userRole->id,
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);
    }
}
