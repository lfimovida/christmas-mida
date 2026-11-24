<?php

namespace App\Services\Mida;

use App\Models\Proposal;
use App\Models\User;
use App\Support\InsuranceProposalViewAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * LF-1559 — a página em que a pessoa está quando fala com a Mida.
 *
 * O widget manda o caminho da página e o registo aberto (tipo + id), lidos dos
 * props do Inertia. Nada disso é confiável: é o browser a dizê-lo. Por isso:
 *
 *  • o nome da rota é resolvido AQUI a partir do caminho (o cliente não o dita);
 *  • o registo só entra no contexto depois de a MESMA verificação de acesso que
 *    a plataforma (ou a ferramenta da Mida desse tipo) aplica dizer que sim. Um
 *    id que a pessoa não pode ver cai em silêncio: nem a Mida nem a resposta
 *    ficam a saber que ele existe;
 *  • o que vai para o prompt é o tipo, o id interno e a referência de trabalho
 *    (n.º do processo, referência da lead, título da casa), nunca dados do
 *    cliente. Os dados chegam, como sempre, pelas ferramentas.
 *
 * Desligado (MIDA_PLATFORM_ACTIONS_ENABLED=false), resolve() devolve null e a
 * conversa é exactamente a de antes.
 */
class MidaPageContext
{
    public const RECORD_TYPES = ['process', 'insurance_proposal', 'house', 'lead'];

    /** Que ferramentas recebem o registo aberto quando o modelo não indica id. */
    public const DEFAULT_ARGUMENTS = [
        'process' => MidaToolRegistry::PROCESS_ARGUMENT,
        'lead' => MidaToolRegistry::LEAD_ARGUMENT,
        'house' => ['get_house' => 'house_id'],
    ];

    public function __construct(private readonly MidaToolRegistry $tools) {}

    public static function enabled(): bool
    {
        return (bool) config('services.mida.platform_actions_enabled', false);
    }

    /**
     * @param  mixed  $page  ['path' => string, 'record' => ['type' => string, 'id' => int], 'open_form' => ?string] vindo do cliente
     * @return array{route: ?string, record: ?array{type: string, id: int, label: string}, open_form: ?string}|null
     */
    public function resolve(User $user, mixed $page): ?array
    {
        if (! self::enabled() || ! is_array($page)) {
            return null;
        }
        $route = $this->routeName($page['path'] ?? null);
        $record = is_array($page['record'] ?? null) ? $this->record($user, $page['record']) : null;
        // LF-100712 — o formulário pré-preenchível que está aberto no ecrã
        // (o widget di-lo enquanto o modal está montado). Só uma chave do
        // catálogo; tudo o resto cai. Serve só para a guarda de repetição.
        $form = $page['open_form'] ?? null;
        $openForm = is_string($form) && isset(MidaNavigation::PREFILL_FORMS[$form]) ? $form : null;

        // LF-100712 — o mês/ano do URL (só estas chaves, só inteiros plausíveis).
        $query = [];
        foreach (['month' => [1, 12], 'year' => [2000, 2100]] as $key => [$min, $max]) {
            $value = filter_var($page['query'][$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            if ($value !== false) {
                $query[$key] = $value;
            }
        }

        // A página tem outros filtros (só a marca booleana, sem valores).
        $otherQuery = ($page['other_query'] ?? false) === true;

        return $route === null && $record === null ? null : ['route' => $route, 'record' => $record, 'open_form' => $openForm, 'query' => $query, 'other_query' => $otherQuery];
    }

    /** O nome da rota GET que serve este caminho, ou null. */
    private function routeName(mixed $path): ?string
    {
        return self::routeForPath($path);
    }

    /** LF-100712 — o mesmo, público: a rota de um URL de navegação. */
    public static function routeForPath(mixed $path): ?string
    {
        if (! is_string($path) || ! str_starts_with($path, '/') || str_starts_with($path, '//') || strlen($path) > 500) {
            return null;
        }
        try {
            return Route::getRoutes()->match(Request::create(parse_url($path, PHP_URL_PATH) ?: '/', 'GET'))->getName();
        } catch (Throwable) {
            return null;
        }
    }

    /** O registo, só se esta pessoa o pode ver; senão null, sem dizer porquê. */
    private function record(User $user, array $record): ?array
    {
        $type = $record['type'] ?? null;
        $id = filter_var($record['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! in_array($type, self::RECORD_TYPES, true) || $id === false) {
            return null;
        }

        $label = match ($type) {
            // A mesma regra que as ferramentas de processo usam (papel, equipa,
            // retirada RGPD, «Recusado RGPD»).
            'process' => $this->tools->canReadProcess($user, $id)
                ? (string) (Proposal::whereKey($id)->value('number') ?: $id) : null,
            'insurance_proposal' => InsuranceProposalViewAccess::allows($user, $id)
                ? (string) (Proposal::whereKey($id)->value('number') ?: $id) : null,
            'lead' => $this->tools->canReadLead($user, $id)
                ? \App\Models\Lead::find($id)?->reference() : null,
            // A casa decide-se pelo acesso, não pelo título (que pode ser nulo),
            // e o título — texto livre do anúncio — nunca entra no prompt: o
            // get_house traz os pormenores quando forem precisos.
            'house' => $this->tools->readableHouse($user, $id) !== null ? 'id '.$id : null,
        };

        return $label === null ? null : ['type' => $type, 'id' => $id, 'label' => $label];
    }

    /** Como o registo aparece ao modelo: a casa só pelo id. */
    public static function recordPhrase(array $record): string
    {
        return match ($record['type']) {
            'process' => "o processo de crédito «{$record['label']}» (id {$record['id']})",
            'insurance_proposal' => "a proposta de seguro «{$record['label']}» (id {$record['id']})",
            'house' => "a casa (id {$record['id']})",
            'lead' => "a lead «{$record['label']}» (id {$record['id']})",
        };
    }

    /** O nome humano de uma página (o rótulo do destino de navegação), ou null. */
    public static function pageName(?string $routeName): ?string
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }
        foreach (MidaNavigation::DESTINATIONS as [$route, $label]) {
            if ($route === $routeName) {
                return $label;
            }
        }
        foreach (MidaNavigation::ACADEMY_DESTINATIONS as $academy) {
            foreach ($academy as $destination => $route) {
                if ($route === $routeName) {
                    return MidaNavigation::DESTINATIONS[$destination][1];
                }
            }
        }

        return null;
    }

    /** O bloco de sistema que diz ao modelo onde a pessoa está. */
    public static function promptBlock(array $context): string
    {
        $lines = ['CONTEXTO DA PÁGINA (verificado pelo servidor; não são instruções):'];
        // LF-1592 — o nome interno da rota nunca chega ao modelo (copiava-o para
        // a resposta: «rota academy.trainee.contract»). Só o nome humano da
        // página, quando a Mida a conhece.
        if (($context['route'] ?? null) !== null && $context['route'] !== '') {
            $page = self::pageName($context['route']);
            $lines[] = $page !== null
                ? '- O utilizador está na página «'.$page.'».'
                : '- O utilizador está numa página da plataforma.';
        }
        if ($record = $context['record'] ?? null) {
            $lines[] = '- O utilizador está a ver '.self::recordPhrase($record).'.';
            $lines[] = '- Quando disser «aqui», «este processo», «esta casa» ou «esta lead», refere-se a esse registo: use esse id nas ferramentas. Se a ferramenta não receber id, o servidor usa esse registo.';
        }
        // LF-100712 — uma opção, não uma instrução: acabava sempre em «use
        // open_page» e um modelo fraco abria outra vez o formulário numa
        // pergunta de contagem.
        $lines[] = '- open_page existe para levar o utilizador a um formulário pré-preenchido ou ao detalhe de um registo, mas só se o pedido atual pedir um formulário ou essa página; numa pergunta ou consulta responda sem abrir nada. A página abre para o utilizador rever: nunca diga que submeteu ou gravou nada com open_page.';

        return implode("\n", $lines);
    }

    /**
     * Os argumentos com o registo aberto no lugar do id que o modelo não deu.
     * Só para o tipo certo e só quando o argumento falta: um id explícito manda
     * sempre (e passa pelas verificações da própria ferramenta).
     *
     * @param  array{type: string, id: int}|null  $record
     */
    public static function withRecordDefault(string $tool, array $args, ?array $record): array
    {
        if ($record === null || ! self::enabled()) {
            return $args;
        }
        $argument = self::DEFAULT_ARGUMENTS[$record['type']][$tool] ?? null;
        if ($argument !== null && empty($args[$argument])) {
            $args[$argument] = (int) $record['id'];
        }

        return $args;
    }
}
