<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Decisão da reunião de 13/08: o Parceiro(a) de Negócio NÃO é um papel/login na
 * plataforma — é um contacto reutilizável (tabela business_partners). Remove o
 * papel Spatie "BusinessPartner" que a v1 do PR #148 criou em ambientes de
 * teste (nunca chegou a main), incluindo quaisquer atribuições a utilizadores,
 * para garantir que nenhum "parceiro" consegue autenticar-se com acessos de
 * plataforma.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        $roleIds = DB::table('roles')->where('name', 'BusinessPartner')->pluck('id');

        if ($roleIds->isEmpty()) {
            return;
        }

        if (Schema::hasTable('model_has_roles')) {
            DB::table('model_has_roles')->whereIn('role_id', $roleIds)->delete();
        }
        if (Schema::hasTable('role_has_permissions')) {
            DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->delete();
        }

        DB::table('roles')->whereIn('id', $roleIds)->delete();

        // Spatie guarda o mapa de roles em cache — invalida-o para o papel
        // desaparecer imediatamente das enumerações (Role::all(), etc.).
        try {
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (\Throwable $e) {
            // Cache indisponível durante a migração — ignora.
        }
    }

    public function down(): void
    {
        // Sem reversão: o papel foi removido por decisão de produto.
    }
};
