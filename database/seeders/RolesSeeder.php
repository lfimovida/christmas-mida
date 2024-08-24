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
        Role::findOrCreate('SuperAdmin');
        Role::findOrCreate('Consultor');
        Role::findOrCreate('DiretorDeEquipa');
        Role::findOrCreate('DiretorDeDistritoJunior');
        Role::findOrCreate('CEO');
        Role::findOrCreate('Coordenador');
        Role::findOrCreate('CoordenadorNacional');
        Role::findOrCreate('DiretorFinanceiro');
        Role::findOrCreate('DiretorDeOperações');
        Role::findOrCreate('CoordenadorAdministrativo');
        Role::findOrCreate('DirectorDeMarketing');
    }
}
