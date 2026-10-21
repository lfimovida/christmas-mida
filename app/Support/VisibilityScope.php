<?php

namespace App\Support;

use App\Models\GeneralSetting;
use App\Models\User;

/**
 * LF-100309 / LF-1398 — até onde um papel da hierarquia vê a rede.
 *
 * Regra de produto (Francisco Barbosa, 23/09/2026): «No organograma o DE só deve
 * ter acesso à sua equipa e ao seu superior. Por agora.» O André alargou-a ao
 * DDJ e ao recrutamento (cada um só vê os SEUS candidatos) e, por causa do
 * «por agora», pediu que fosse uma DEFINIÇÃO de backoffice e não código fixo:
 * alargar a visão de um papel não pode precisar de um PR.
 *
 * UMA definição, lida SÓ por esta classe: `visibility_scope_by_role` em
 * Definições Gerais, um mapa papel → âmbito. Os ecrãs que a aplicam leem
 * daqui e de mais lado nenhum — o organograma (OrganogramaController), o
 * separador Equipa do dashboard do DE/DDJ (DashboardController::team), a lista
 * e ficha de candidatos (AcademyCandidatePolicy / AcademyCandidatesController)
 * e, desde o LF-1380, o dashboard do Diretor de Operações
 * (DashboardController::readsWholeNetwork / structureScopeIds).
 * Se um dia o valor mudar, muda em todos ao mesmo tempo.
 *
 * Exceção deliberada (LF-100196, decisão do André 29/09): o VALOR de carteira
 * que o DE/DDJ recebe em /equipa fica sempre na própria estrutura, seja qual
 * for esta definição (DashboardAccess::walletValuesFor) — um montante é mais
 * sensível do que um nome.
 *
 * Âmbitos:
 *   - `propria_estrutura` — a equipa própria (subárvore por `supervisor_id`) e,
 *     no organograma, o superior direto. É o valor por omissão dos papéis da
 *     rede comercial (DE, DDJ, Consultor, Formando).
 *   - `rede_inteira`      — a rede toda, como antes desta definição existir.
 *     É o valor por omissão do Diretor de Operações (LF-1380): antes de ser
 *     governado ele já via a rede toda no organograma e nos candidatos, e a
 *     entrada dele nesta definição não pode mudar o que esses ecrãs mostram.
 *
 * Só governa os papéis de ROLES. Para qualquer outro papel a resposta é
 * `rede_inteira`, o que quer dizer «esta definição não restringe nada»: cada
 * ecrã continua a aplicar as regras próprias que já tinha para esse papel.
 *
 * Utilizadores com vários papéis: vale a UNIÃO (como em todo o lado com
 * hasAnyRole). Só fica restrito quem tem um papel governado a
 * `propria_estrutura` E nenhum outro papel que veja mais — os de NARROWER_ROLES
 * (consultor, formando…) não alargam nada, qualquer outro papel alarga.
 */
final class VisibilityScope
{
    public const OWN_STRUCTURE = 'propria_estrutura';

    public const WHOLE_NETWORK = 'rede_inteira';

    public const SETTING_KEY = 'visibility_scope_by_role';

    /** Papéis que esta definição governa, com a etiqueta do ecrã de definições. */
    public const ROLES = [
        'TeamDirector' => 'Diretor de Equipa',
        'JuniorDistrictDirector' => 'Diretor Distrital Júnior',
        // LF-100323 (André, 24/09): a mesma regra para o Consultor e o
        // Formando. Não têm subárvore, por isso na prática veem o superior
        // direto e eles próprios no organograma. Só o organograma os lê: o
        // separador Equipa e os candidatos já lhes estão fechados.
        // LF-100195 (André, 20/10): o organograma passou a ser só de quem gere
        // a equipa (OrganogramaAccess), por isso hoje nenhum ecrã lê estas
        // duas entradas — ficam até se decidir retirá-las da definição.
        'Consultant' => 'Consultor',
        'Trainee' => 'Formando',
        // LF-1380 — o dashboard do Diretor de Operações (separadores C's / DE's /
        // DDJ's e os números da empresa: Leads, Crédito, Produção,
        // Análise) e, pela regra geral, o organograma e os candidatos.
        'OperationsDirector' => 'Diretor de Operações',
    ];

    /** Valor por omissão (e quando a linha da definição não existe ou está corrompida). */
    public const DEFAULTS = [
        'TeamDirector' => self::OWN_STRUCTURE,
        'JuniorDistrictDirector' => self::OWN_STRUCTURE,
        'Consultant' => self::OWN_STRUCTURE,
        'Trainee' => self::OWN_STRUCTURE,
        // LF-1380 — rede inteira: é o que o Diretor de Operações via antes de
        // entrar na definição (não era governado). A L&F restringe-o em
        // Definições Gerais sem PR.
        'OperationsDirector' => self::WHOLE_NETWORK,
    ];

    public const VALUES = [
        self::OWN_STRUCTURE => 'Equipa própria e superior direto',
        self::WHOLE_NETWORK => 'Rede inteira',
    ];

    /**
     * Papéis que, somados a um papel governado, não dão mais visão do que ele —
     * ficam abaixo na hierarquia. Qualquer papel fora desta lista e fora de
     * ROLES (CEO, Coordenador Nacional…) vê mais, e a união dá-lhe a rede
     * inteira. O Diretor de Operações está em ROLES desde o LF-1380: alarga
     * pela sua própria definição (por omissão, a rede inteira).
     */
    public const NARROWER_ROLES = ['Consultant', 'Trainee', 'RealEstateAgent', 'Inactive'];

    /**
     * O mapa completo papel → âmbito, com os valores por omissão por baixo do
     * que estiver gravado. Um valor desconhecido na BD cai no valor por omissão
     * do papel (o restrito para a rede comercial; a rede inteira para o Diretor
     * de Operações, que é o que ele via antes de ser governado).
     *
     * @return array<string, string>
     */
    public static function settings(): array
    {
        $stored = GeneralSetting::getValue(self::SETTING_KEY);

        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }

        $stored = is_array($stored) ? $stored : [];
        $result = self::DEFAULTS;

        foreach (array_keys(self::ROLES) as $role) {
            $value = $stored[$role] ?? null;
            if (is_string($value) && array_key_exists($value, self::VALUES)) {
                $result[$role] = $value;
            }
        }

        return $result;
    }

    /**
     * O âmbito que se aplica a este utilizador.
     *
     * `$wideningRoles`: num ecrã com a sua própria lista de quem lê, só esses
     * papéis alargam pela união (revisão do PR #384: um DE que também é
     * Formador não pode ler as fichas de candidatos da rede toda, porque um
     * Formador sozinho não lê nenhuma). Sem a lista, vale a regra geral: todo
     * o papel fora de NARROWER_ROLES alarga.
     *
     * @param  list<string>|null  $wideningRoles
     */
    public static function for(?User $user, ?array $wideningRoles = null): string
    {
        if (! $user) {
            return self::OWN_STRUCTURE;
        }

        $held = $user->getRoleNames()->all();
        $governed = array_values(array_intersect($held, array_keys(self::ROLES)));

        // Papel que a definição não governa: nada a restringir aqui.
        if ($governed === []) {
            return self::WHOLE_NETWORK;
        }

        $settings = self::settings();

        foreach ($governed as $role) {
            // Num ecrã com lista própria de quem lê, um papel governado que
            // não está nela não alarga nada (LF-100323: um DE que também seja
            // Consultor não passa a ler os candidatos da rede porque alguém pôs
            // o Consultor em `rede_inteira` — um Consultor não lê candidatos).
            if ($wideningRoles !== null && ! in_array($role, $wideningRoles, true)) {
                continue;
            }
            if ($settings[$role] === self::WHOLE_NETWORK) {
                return self::WHOLE_NETWORK;
            }
        }

        // Um papel acima (ou ao lado) que já vê a rede ganha — união de papéis.
        $others = $wideningRoles === null
            ? array_diff($held, $governed, self::NARROWER_ROLES)
            : array_diff(array_intersect($held, $wideningRoles), $governed);

        return $others === [] ? self::OWN_STRUCTURE : self::WHOLE_NETWORK;
    }

    /**
     * Verdadeiro quando este utilizador só pode ver a própria estrutura.
     *
     * @param  list<string>|null  $wideningRoles  ver for()
     */
    public static function restrictsToOwnStructure(?User $user, ?array $wideningRoles = null): bool
    {
        return self::for($user, $wideningRoles) === self::OWN_STRUCTURE;
    }

    /**
     * O valor da definição para UM papel governado, sem união de papéis. Para
     * o ecrã que é desse papel (o separador Equipa do DE ou do DDJ): a rede só
     * chega quando a definição desse papel o diz. Papel não governado: null.
     */
    public static function settingFor(string $role): ?string
    {
        return self::settings()[$role] ?? null;
    }
}
