<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-100159 — declaração, ao nível da rota, de que a autorização desta rota
 * é feita DENTRO do controlador porque depende do recurso (é o meu processo?
 * é da minha equipa? é a minha conversa?) e não cabe num `role:`.
 *
 * Isto NÃO autoriza nada em runtime: deixa passar sempre. A autorização
 * continua a ser a verificação do controlador — o que muda é que ela passa a
 * ser visível em `php artisan route:list`, que era exatamente o que faltava.
 *
 *   Route::patch('/{id}/stage', [...])->middleware('authz:canEditProposal');
 *
 * O valor real vem do par com o teste: WriteRouteAuthorizationTest percorre a
 * lista de rotas e, para cada rota com `authz:<guarda>`, exige que o corpo do
 * método do controlador invoque mesmo essa guarda. Uma rota que escreve sem
 * `authz:` nem middleware de autorização nem entrada na lista de exceções faz
 * a suite falhar; e um `store()` que se esqueça da guarda que o `create()` tem
 * — a forma exata do LF-100158 — também.
 *
 * Ou seja: o middleware declara a intenção, o teste verifica-a estaticamente.
 * Uma declaração que deixe de corresponder ao código fica vermelha em CI em vez
 * de apodrecer em silêncio.
 *
 * @see \Tests\Feature\WriteRouteAuthorizationTest
 */
class AuthorizedInController
{
    /**
     * @param  string  ...$guards  nomes das guardas do controlador (métodos ou
     *                             tokens) que o teste exige encontrar no corpo
     *                             do método encaminhado.
     */
    public function handle(Request $request, Closure $next, string ...$guards): Response
    {
        return $next($request);
    }
}
