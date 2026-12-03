<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class E2ETestSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing')) {
            throw new RuntimeException('E2ETestSeeder só pode ser executado com APP_ENV=testing.');
        }

        $this->call([
            DepartmentSeeder::class,
            RolesAndPermissionsSeeder::class,
            SystemSettingSeeder::class,
            ItTicketCategorySeeder::class,
        ]);

        $departmentId = Department::query()
            ->where('slug', 'departamento-administrativo')
            ->value('id');

        $administrator = User::query()->updateOrCreate(
            ['email' => 'e2e-admin@example.test'],
            [
                'name' => 'Administrador E2E',
                'password' => 'e2e-password-123',
                'department_id' => $departmentId,
                'status' => 'ativo',
            ]
        );
        $administrator->syncRoles(['Administrador Geral']);

        $limitedUser = User::query()->updateOrCreate(
            ['email' => 'e2e-limited@example.test'],
            [
                'name' => 'Usuário limitado E2E',
                'password' => 'e2e-password-123',
                'department_id' => $departmentId,
                'status' => 'ativo',
            ]
        );
        $limitedUser->syncRoles([]);
    }
}
