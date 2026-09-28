<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * O deep link `/comissoes?month=&year=` que a Mida abre (LF-100247).
 *
 * O filtro é sete linhas no ComissoesController::__invoke() e falha em silêncio:
 * se a chave `month`/`year` do array `monthlySummaries` mudar de nome ou de
 * tipo, a Mida navega com sucesso, o utilizador aterra numa lista vazia e nada,
 * em lado nenhum, diz porquê. Não há exceção, não há log, não há 404 — só um
 * ecrã de comissões sem comissões. É precisamente o género de regressão que só
 * um teste apanha.
 *
 * Duas metades:
 *
 *   1. com os dois valores válidos, a página é filtrada para esse mês E o prop
 *      `period` chega ao Inertia (é ele que desenha a tarja «Filtro dos recibos:
 *      MM/AAAA» em Pages/Comissoes/Consultor.jsx — sem ela o utilizador não tem
 *      como saber que está a ver um mês só);
 *   2. um filtro incompleto ou fora de gama NÃO pode rebentar. Isto é um GET de
 *      página, não um formulário: um URL editado à mão ou um link antigo tem de
 *      mostrar a página inteira, que é o que o utilizador pediu. A primeira
 *      versão fazia `request()->validate()` e respondia com um redirect-back
 *      cheio de erros de validação.
 *
 * A fixture é a de TraineeCommissionSummaryTest::commissionFor(), mais o
 * GeneralSetting::publishCommissionMonth() que a visibilidade exige (um
 * Consultant só vê meses publicados).
 */
class ComissoesPeriodFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
    }

    private function pendingReceiptStatus(): CommissionStatus
    {
        $status = CommissionStatus::where('slug', 'pending-receipt')->first();

        if (!$status) {
            $status = new CommissionStatus();
            $status->name = 'Pendente de Recibo';
            $status->slug = 'pending-receipt';
            $status->save();
        }

        return $status;
    }

    private function commissionFor(User $user, int $year, int $month): Commission
    {
        return Commission::create([
            'user_id' => $user->id,
            'year' => $year,
            'month' => $month,
            'commission_status_id' => $this->pendingReceiptStatus()->id,
            'total_api' => 15000,
            'gross_commission' => 1200,
            'retention_fund' => 120,
            'net_amount' => 1080,
        ]);
    }

    /** Um consultor com dois meses publicados — sem dois, filtrar não prova nada. */
    private function consultantWithTwoPublishedMonths(): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('Consultant');

        $this->commissionFor($user, 2026, 8);
        $this->commissionFor($user, 2026, 9);
        GeneralSetting::publishCommissionMonth(2026, 8);
        GeneralSetting::publishCommissionMonth(2026, 9);

        return $user;
    }

    /** @return array<string, mixed> */
    private function propsOf(\Illuminate\Testing\TestResponse $response): array
    {
        return $response->viewData('page')['props'];
    }

    public function test_without_a_period_every_published_month_is_listed(): void
    {
        $user = $this->consultantWithTwoPublishedMonths();

        $response = $this->actingAs($user)->get('/comissoes');

        $response->assertOk();
        $props = $this->propsOf($response);

        $this->assertNull($props['period'], 'Sem query string não há filtro — nem tarja.');
        $this->assertSame([9, 8], collect($props['monthlySummaries'])->pluck('month')->all());
    }

    public function test_the_deep_link_filters_the_receipts_to_that_month(): void
    {
        $user = $this->consultantWithTwoPublishedMonths();

        $response = $this->actingAs($user)->get('/comissoes?month=9&year=2026');

        $response->assertOk();
        $props = $this->propsOf($response);

        // Inteiros, não as strings da query string: é o prop que desenha a tarja.
        $this->assertSame(['month' => 9, 'year' => 2026], $props['period']);
        $this->assertSame(
            [9],
            collect($props['monthlySummaries'])->pluck('month')->all(),
            'O deep link da Mida tem de deixar SÓ o mês pedido. Uma lista vazia aqui '
            . 'significa que a chave month/year do sumário mudou e ninguém deu por isso.'
        );
    }

    /**
     * Um GET de página não é um formulário: um filtro pela metade, fora de gama
     * ou não numérico mostra a página inteira, sem tarja e sem redirect-back.
     */
    public function test_an_incomplete_or_invalid_period_shows_the_whole_page(): void
    {
        $user = $this->consultantWithTwoPublishedMonths();

        foreach ([
            '?month=9',                 // só metade
            '?year=2026',               // a outra metade
            '?month=13&year=2026',      // fora de gama
            '?month=0&year=2026',
            '?month=9&year=1800',
            '?month=abc&year=2026',     // não numérico
        ] as $queryString) {
            $response = $this->actingAs($user)->get('/comissoes' . $queryString);

            $response->assertOk();
            $props = $this->propsOf($response);

            $this->assertNull($props['period'], $queryString);
            $this->assertSame(
                [9, 8],
                collect($props['monthlySummaries'])->pluck('month')->all(),
                "Com «{$queryString}» a página tem de vir inteira, não filtrada por um valor que não se validou."
            );
        }
    }

    /** O filtro é só uma vista: nunca pode mostrar um mês que não está publicado. */
    public function test_the_filter_never_widens_what_the_profile_may_see(): void
    {
        $user = $this->consultantWithTwoPublishedMonths();
        $this->commissionFor($user, 2026, 7);   // criada, NÃO publicada

        $response = $this->actingAs($user)->get('/comissoes?month=7&year=2026');

        $response->assertOk();
        $props = $this->propsOf($response);

        $this->assertSame(['month' => 7, 'year' => 2026], $props['period']);
        $this->assertSame(
            [],
            collect($props['monthlySummaries'])->pluck('month')->all(),
            'Um mês por publicar continua invisível mesmo quando o deep link o pede.'
        );
    }
}
