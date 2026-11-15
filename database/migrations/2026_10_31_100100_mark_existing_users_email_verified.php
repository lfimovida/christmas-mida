<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-100154 — o User passa a implementar MustVerifyEmail, e a partir daí o
 * middleware `verified` (em /pagina-inicial e em grande parte da aplicação)
 * manda para /verificar-email quem tenha email_verified_at a null. A
 * plataforma nunca exigiu verificação: no DEV (cópia de produção, 31/10)
 * 405 de 416 contas estavam a null. Sem isto, o deploy fechava a porta a
 * quase toda a gente.
 *
 * Todas estas contas foram criadas pela casa (equipa, Academia, importação),
 * por isso ficam marcadas como verificadas agora. Corre em SQL directo: não
 * dispara eventos do modelo nem toca no updated_at.
 *
 * down() não desfaz: não há forma de distinguir as contas marcadas aqui das
 * verificadas depois, e repor null voltava a trancá-las.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => now()]);
    }

    public function down(): void
    {
        // Intencionalmente vazio (ver acima).
    }
};
