<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class RolesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Role::findOrCreate('Super Admin');
        Role::findOrCreate('Consultor');
        Role::findOrCreate('Diretor De Equipa');
        Role::findOrCreate('Diretor De Distrito Junior');
        Role::findOrCreate('CEO');
        Role::findOrCreate('Coordenador');
        Role::findOrCreate('Coordenador Nacional');
        Role::findOrCreate('Diretor Financeiro');
        Role::findOrCreate('Diretor De Operações');
        Role::findOrCreate('Coordenador Administrativo');
        Role::findOrCreate('Director De Marketing');
    }
}
