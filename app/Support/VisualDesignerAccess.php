<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Routing\Route;

/**
 * LF-1437 — o papel «3D Designer» é NEGADO POR OMISSÃO (decisão André, 29/09).
 *
 * Quem o tem só publica os modelos 3D da Mida; pode ser alguém de fora da
 * estrutura comercial. O resto da plataforma é permissivo com papéis que não
 * aparecem em nenhuma lista (o Centro de Leads, por exemplo, mostra a bolsa e
 * as leads sem dono a qualquer autenticado), por isso este papel não passa por
 * essas listas: tem a sua própria lista de rotas permitidas e tudo o resto é
 * recusado (RestrictVisualDesigner, grupos web e api). Uma rota nova fica
 * recusada sem ninguém ter de se lembrar dela.
 *
 * A Mida segue a mesma regra: das ferramentas «para todos» ('*') este papel
 * só recebe as de MIDA_TOOLS, nenhuma com leads, processos, apólices ou
 * comissões; o resumo proativo (digest) fica vazio.
 */
final class VisualDesignerAccess
{
    public const ROLE = '3D Designer';

    /**
     * Nomes de rota (padrões Str::is) que o papel pode abrir: página inicial,
     * perfil (e a própria password/verificação de email), manual, logout,
     * a Mida e a gestão dos assets visuais.
     */
    public const ALLOWED_ROUTES = [
        'home',
        'homepage',
        'profile.*',
        'password.update',
        'password.confirm',
        'logout',
        'verification.*',
        'manual.index',
        'manual.show',
        // LF-1553 — a página inicial dela tem visita guiada: sem esta rota o
        // «visto/saltado» era recusado (403) e a visita abria em cada visita.
        'guided-tours.progress',
        'mida.*',
        'admin.mida-assets.*',
        // Textos legais (RGPD): o rodapé e o banner de cookies apontam para eles.
        'privacy-policy',
        'cookies',
        'terms-of-use',
    ];

    /**
     * Dentro de `mida.*`, o que continua recusado. LF-1676: as corridas do
     * browser (portal da Real Vida); o papel nem tem a ferramenta. LF-1661: os
     * anexos do chat (documentos de clientes e fotos de CC); o papel não vê
     * processos nem tem ferramentas para os arquivar; alargar isto é uma decisão.
     */
    public const DENIED_ROUTES = [
        'mida.attachments.*',
        'mida.browser.*',
    ];

    /** Rotas sem nome, por método + URI: o POST de «confirmar password». */
    public const ALLOWED_UNNAMED = [
        'POST confirmar-password',
    ];

    /** Ferramentas da Mida sem dados de negócio: a própria pessoa, o manual, navegação, memória. */
    public const MIDA_TOOLS = [
        'navigate_platform',
        'get_current_user',
        'search_user_manual',
        'remember',
        'forget',
    ];

    public static function restricts(?User $user): bool
    {
        // Pelos nomes (como o resto da Mida), não por hasRole(): um só papel por
        // utilizador, e os utilizadores sintéticos dos testes de avaliação da
        // Mida respondem a getRoleNames() sem tabela de papéis.
        return $user !== null && $user->getRoleNames()->contains(self::ROLE);
    }

    /**
     * Os ids de quem tem o papel, para filtrar destinatários em lote (LF-100429:
     * os emails de aniversários dos clientes). Pela tabela de papéis, sem
     * User::role(), que rebenta se o papel ainda não existir.
     *
     * @return int[]
     */
    public static function userIds(): array
    {
        return User::whereHas('roles', fn ($q) => $q->where('name', self::ROLE))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public static function allowsRoute(Route $route, string $method): bool
    {
        $name = $route->getName();
        if ($name === null || $name === '') {
            return in_array(strtoupper($method).' '.$route->uri(), self::ALLOWED_UNNAMED, true);
        }

        foreach (self::DENIED_ROUTES as $pattern) {
            if (\Illuminate\Support\Str::is($pattern, $name)) {
                return false;
            }
        }

        foreach (self::ALLOWED_ROUTES as $pattern) {
            if (\Illuminate\Support\Str::is($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    public static function allowsMidaTool(string $tool): bool
    {
        return in_array($tool, self::MIDA_TOOLS, true);
    }
}
