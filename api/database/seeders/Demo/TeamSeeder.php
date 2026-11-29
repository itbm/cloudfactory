<?php

namespace Database\Seeders\Demo;

use App\Enums\Role;
use App\Enums\TeamRole;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Hash;

/** The team roles of the sample users (docs/security.md#team-roles). */
class TeamSeeder extends AreaSeeder
{
    public function run(): void
    {
        $this->user('operations@example.com')->forceFill(['team_role' => TeamRole::Operator])->save();
        $this->user('finance@acme.example.com')->forceFill(['team_role' => TeamRole::Viewer])->save();

        $support = User::create(['name' => 'Jo Support', 'email' => 'helpdesk@example.com', 'password' => Hash::make(DemoSeeder::PASSWORD)]);
        $support->forceFill(['role' => Role::Administrator, 'team_role' => TeamRole::Support, 'created_at' => now()->subDays(12)])->save();
    }
}
