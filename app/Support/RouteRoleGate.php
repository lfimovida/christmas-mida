<?php

namespace App\Support;

use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use LogicException;

/**
 * LF-100338 — «este utilizador passa o `role:` desta rota?», lido da PRÓPRIA
 * declaração da rota em routes/*.php.
 *
 * Várias rotas da página inicial (PDEADS, Escriturados, Gerar Comissões,
 * Sincronização RVS) são guardadas só por `role:A|B` na definição da rota. Para
 * o cartão seguir a rota sem copiar a lista de papéis para outro sítio, lê-se a
 * lista daí: mudar os papéis em routes/web.php muda o cartão ao mesmo tempo.
 *
 * Mesma semântica que RoleMiddleware: hasAnyRole (união de papéis). Uma rota
 * com dois `role:` exige os dois. As duas grafias da lista valem: `role:A|B`
 * (o Spatie parte no `|`) e `role:A,B` (o Laravel parte no `,` e passa cada
 * papel como argumento). Uma rota sem `role:` é um erro de quem chama (a
 * guarda dela é outra) — nunca um «deixa entrar» silencioso.
 *
 * Onde rebenta: isto corre em HandleInertiaRequests::share(), ou seja, em TODAS
 * as páginas Inertia (incluindo o login). Nos testes e em local o erro é
 * lançado — HomepageCardRouteCoherenceTest abre a página inicial com todos os
 * papéis e fica vermelho. Noutro ambiente (dev, staging, prod) o erro é
 * reportado (GlitchTip) e o cartão fica escondido: um cartão a menos, nunca um
 * 500 em todas as páginas.
 */
final class RouteRoleGate
{
    public static function allows(?User $user, string $routeName): bool
    {
        try {
            $lists = self::roleLists($routeName);
        } catch (LogicException $e) {
            if (app()->runningUnitTests() || app()->isLocal()) {
                throw $e;
            }
            report($e);

            return false;
        }

        if ($user === null) {
            return false;
        }

        foreach ($lists as $roles) {
            if (! $user->hasAnyRole($roles)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<list<string>> uma lista de papéis por `role:` da rota */
    public static function roleLists(string $routeName): array
    {
        $route = Route::getRoutes()->getByName($routeName);
        if ($route === null) {
            throw new LogicException("RouteRoleGate: a rota {$routeName} não existe");
        }

        $lists = [];
        foreach ($route->middleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            foreach (['role:', RoleMiddleware::class.':'] as $prefix) {
                if (str_starts_with($middleware, $prefix)) {
                    $lists[] = preg_split('/[|,]/', substr($middleware, strlen($prefix)), -1, PREG_SPLIT_NO_EMPTY);
                }
            }
        }

        if ($lists === []) {
            throw new LogicException("RouteRoleGate: a rota {$routeName} não tem middleware role: — a guarda dela é outra");
        }

        return $lists;
    }
}
