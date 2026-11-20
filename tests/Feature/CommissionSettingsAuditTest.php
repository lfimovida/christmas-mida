<?php

namespace Tests\Feature;

use App\Models\CommissionSetting;
use App\Models\CommissionSettingAudit;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-100972 (auditoria ronda 11) — Definições de comissões: gravar taxas na
 * página, as linhas de auditoria que isso escreve, a exceção por Gestora de
 * Crédito e a leitura das taxas de meses passados a partir dessa auditoria.
 * Só o comando commissions:set-rate tinha testes; a página, a exceção e o
 * histórico não tinham nenhum.
 *
 * Os meses passados recalculam-se com a taxa em vigor nesse mês, lida do
 * old_value da primeira alteração feita depois desse dia. Por isso estes
 * testes olham para o que fica gravado na auditoria, não só para o valor.
 */
class CommissionSettingsAuditTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/definicoes-comissoes';

    private User $fd;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00'));
        $this->seed(RolesSeeder::class);

        // Linhas criadas pelas migrações não contam para estes testes.
        CommissionSettingAudit::query()->delete();

        $this->ceo = $this->userWithRole('CEO');
        $this->fd = $this->userWithRole('FinancialDirector');
    }

    protected function tearDown(): void
    {
        CommissionSetting::$useCurrentRates = false;
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function userWithRole(string $role, string $name = null): User
    {
        $user = User::factory()->create($name ? ['name' => $name] : []);
        $user->assignRole($role);

        return $user;
    }

    private function setting(string $key, string $value, array $extra = []): CommissionSetting
    {
        return CommissionSetting::create(array_merge([
            'category' => 'global',
            'role' => 'Consultant',
            'insurance_type_slug' => 'audit11-type',
            'setting_key' => $key,
            'setting_value' => $value,
            'value_type' => 'decimal',
        ], $extra));
    }

    private function generalGcFee(string $value): CommissionSetting
    {
        $row = CommissionSetting::updateOrCreate(
            ['category' => 'credit_gc_process_fee', 'role' => 'CreditTeamManager', 'user_id' => null,
                'insurance_type_slug' => null, 'setting_key' => 'percentage'],
            ['setting_value' => $value, 'value_type' => 'decimal']
        );
        CommissionSettingAudit::query()->delete();

        return $row;
    }

    private function audit(CommissionSetting $s, ?string $old, string $new, string $at, string $reason = null): CommissionSettingAudit
    {
        return CommissionSettingAudit::create([
            'commission_setting_id' => $s->id, 'old_value' => $old, 'new_value' => $new,
            'changed_by' => $this->ceo->id, 'change_reason' => $reason, 'created_at' => $at,
        ]);
    }

    // ——— Gravar na página ———

    public function test_a_changed_rate_is_saved_with_one_audit_row_and_an_unchanged_one_is_skipped(): void
    {
        $changed = $this->setting('first_year', '0.05');
        $same = $this->setting('wallet', '0.02');

        $this->actingAs($this->fd)->from(self::URL)->post(self::URL, [
            'changes' => [
                ['id' => $changed->id, 'setting_value' => '0.06'],
                ['id' => $same->id, 'setting_value' => '0.02'],
            ],
            'change_reason' => 'acerto de outubro',
        ])->assertRedirect(self::URL)
            ->assertSessionHas('success', 'Configurações atualizadas com sucesso (1 alterações).');

        $changed->refresh();
        $this->assertSame('0.06', $changed->setting_value);
        $this->assertSame($this->fd->id, (int) $changed->updated_by);

        $audit = CommissionSettingAudit::sole();
        $this->assertSame($changed->id, (int) $audit->commission_setting_id);
        $this->assertSame(['0.05', '0.06', $this->fd->id, 'acerto de outubro'],
            [$audit->old_value, $audit->new_value, (int) $audit->changed_by, $audit->change_reason]);
        $this->assertSame('2026-11-10 12:00:00', $audit->created_at->toDateTimeString());

        $this->assertSame('0.02', $same->fresh()->setting_value);
        $this->assertNull($same->fresh()->updated_by);
    }

    public function test_a_blank_general_rate_is_refused_but_a_blank_exception_clears_it_and_keeps_the_row(): void
    {
        $general = $this->setting('first_year', '0.05');
        $gc = $this->userWithRole('CreditTeamManager');
        $exception = $this->setting('first_year', '0.07', ['user_id' => $gc->id]);

        $this->actingAs($this->fd)->from(self::URL)->post(self::URL, [
            'changes' => [
                ['id' => $general->id, 'setting_value' => ''],
                ['id' => $exception->id, 'setting_value' => ''],
            ],
        ])->assertSessionHas('success', 'Configurações atualizadas com sucesso (1 alterações).');

        $this->assertSame('0.05', $general->fresh()->setting_value);
        $this->assertSame(0, CommissionSettingAudit::where('commission_setting_id', $general->id)->count());

        $this->assertSame('', $exception->fresh()->setting_value);
        $audit = CommissionSettingAudit::where('commission_setting_id', $exception->id)->sole();
        $this->assertSame(['0.07', ''], [$audit->old_value, $audit->new_value]);
    }

    public function test_a_failure_on_the_second_change_rolls_back_the_first(): void
    {
        $a = $this->setting('first_year', '0.05');
        $b = $this->setting('wallet', '0.02');

        $writes = 0;
        CommissionSettingAudit::creating(function () use (&$writes) {
            if (++$writes === 2) {
                throw new \RuntimeException('audit write failed');
            }
        });

        $this->actingAs($this->fd)->from(self::URL)->post(self::URL, [
            'changes' => [
                ['id' => $a->id, 'setting_value' => '0.06'],
                ['id' => $b->id, 'setting_value' => '0.03'],
            ],
        ])->assertSessionHas('error', 'Erro ao atualizar configurações.');

        $this->assertSame('0.05', $a->fresh()->setting_value);
        $this->assertSame('0.02', $b->fresh()->setting_value);
        $this->assertSame(0, CommissionSettingAudit::count());
    }

    public function test_a_long_reason_and_an_unknown_setting_are_refused_and_change_nothing(): void
    {
        $a = $this->setting('first_year', '0.05');

        $this->actingAs($this->fd)->from(self::URL)->post(self::URL, [
            'changes' => [['id' => $a->id, 'setting_value' => '0.06']],
            'change_reason' => str_repeat('x', 501),
        ])->assertSessionHasErrors('change_reason');

        $this->actingAs($this->fd)->from(self::URL)->post(self::URL, [
            'changes' => [['id' => $a->id + 999, 'setting_value' => '0.06']],
        ])->assertSessionHasErrors('changes.0.id');

        $this->assertSame('0.05', $a->fresh()->setting_value);
        $this->assertSame(0, CommissionSettingAudit::count());
    }

    // ——— Exceção da Gestora de Crédito ———

    public function test_a_gc_exception_is_audited_from_empty_so_past_months_keep_the_general_fee(): void
    {
        $general = $this->generalGcFee('0.0025');
        $gc = $this->userWithRole('CreditTeamManager');

        $this->actingAs($this->fd)->from(self::URL)->post(self::URL . '/excecao-gc', [
            'user_id' => $gc->id, 'percentage' => '0.004', 'change_reason' => 'acordo novembro',
        ])->assertSessionHas('success', "Exceção definida para {$gc->name}.");

        $this->assertSame('0.0025', $general->fresh()->setting_value);
        $row = CommissionSetting::where('category', 'credit_gc_process_fee')->where('user_id', $gc->id)->sole();
        $this->assertSame('0.004', $row->setting_value);
        $this->assertSame($this->fd->id, (int) $row->updated_by);

        $audit = CommissionSettingAudit::where('commission_setting_id', $row->id)->sole();
        $this->assertSame(['', '0.004', $this->fd->id, 'acordo novembro'],
            [$audit->old_value, $audit->new_value, (int) $audit->changed_by, $audit->change_reason]);

        $this->assertSame(0.004, CommissionSetting::getCreditGcProcessFeeRate('CreditTeamManager', Carbon::parse('2026-11-30'), $gc));
        $this->assertSame(0.0025, CommissionSetting::getCreditGcProcessFeeRate('CreditTeamManager', Carbon::parse('2026-10-31'), $gc));
    }

    public function test_a_gc_exception_is_refused_for_other_roles_and_out_of_range_values(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $gc = $this->userWithRole('CreditTeamManager');

        $this->actingAs($this->fd)->from(self::URL)->post(self::URL . '/excecao-gc', [
            'user_id' => $consultant->id, 'percentage' => '0.004',
        ])->assertSessionHas('error', 'Só é possível definir exceções para Gestoras de Crédito.');

        foreach (['1.5', '-0.1'] as $bad) {
            $this->actingAs($this->fd)->from(self::URL)->post(self::URL . '/excecao-gc', [
                'user_id' => $gc->id, 'percentage' => $bad,
            ])->assertSessionHasErrors('percentage');
        }

        $this->assertSame(0, CommissionSetting::whereNotNull('user_id')->count());
        $this->assertSame(0, CommissionSettingAudit::count());
    }

    public function test_setting_the_same_exception_twice_writes_one_audit_row(): void
    {
        $gc = $this->userWithRole('CreditTeamManager');

        $this->assertTrue(CommissionSetting::setCreditGcProcessFeeException($gc, '0.004', $this->fd->id));
        $this->assertFalse(CommissionSetting::setCreditGcProcessFeeException($gc, '0.004', $this->fd->id));

        $this->assertSame(1, CommissionSettingAudit::count());
    }

    public function test_the_fee_falls_back_from_exception_to_general_to_config(): void
    {
        $this->generalGcFee('0.003');
        $a = $this->userWithRole('CreditTeamManager');
        $b = $this->userWithRole('CreditTeamManager');
        CommissionSetting::setCreditGcProcessFeeException($a, '0.004', $this->fd->id);

        $this->assertSame(0.004, CommissionSetting::getCreditGcProcessFeeRate('CreditTeamManager', null, $a));
        $this->assertSame(0.003, CommissionSetting::getCreditGcProcessFeeRate('CreditTeamManager', null, $b));

        // Exceção limpa: volta à taxa geral, não a 0.
        CommissionSetting::setCreditGcProcessFeeException($a, '', $this->fd->id);
        $this->assertSame(0.003, CommissionSetting::getCreditGcProcessFeeRate('CreditTeamManager', null, $a));

        // Sem taxa geral: a de outra gestora nunca serve de taxa geral.
        CommissionSetting::setCreditGcProcessFeeException($a, '0.004', $this->fd->id);
        CommissionSetting::where('category', 'credit_gc_process_fee')->whereNull('user_id')->delete();
        $this->assertSame(
            (float) config('commissions.fundings.credit_gc_process_fee.CreditTeamManager', 0.0025),
            CommissionSetting::getCreditGcProcessFeeRate('CreditTeamManager', null, $b)
        );
    }

    // ——— Taxas de meses passados ———

    public function test_a_change_counts_from_its_own_day_and_the_first_later_change_gives_the_old_rate(): void
    {
        $s = $this->setting('first_year', '0.05');
        $this->audit($s, '0.03', '0.04', '2026-10-01 09:00:00');
        $this->audit($s, '0.04', '0.05', '2026-11-01 09:00:00');

        $rate = fn (?string $day) => CommissionSetting::getRate('global', 'Consultant', 'audit11-type', 'first_year', $day ? Carbon::parse($day) : null);

        $this->assertSame('0.03', $rate('2026-09-30'));
        $this->assertSame('0.04', $rate('2026-10-01'));
        $this->assertSame('0.04', $rate('2026-10-31'));
        $this->assertSame('0.05', $rate('2026-11-01'));
        $this->assertSame('0.05', $rate(null));

        CommissionSetting::$useCurrentRates = true;
        $this->assertSame('0.05', $rate('2026-09-30'));
    }

    public function test_an_audit_with_no_old_value_falls_back_to_the_current_rate(): void
    {
        $s = $this->setting('first_year', '0.05');
        $this->audit($s, null, '0.05', '2026-10-15 09:00:00');

        $this->assertSame('0.05', CommissionSetting::getRate('global', 'Consultant', 'audit11-type', 'first_year', Carbon::parse('2026-09-30')));
    }

    // ——— Histórico e página ———

    public function test_history_lists_newest_first_and_filters_by_category_and_role(): void
    {
        $global = $this->setting('first_year', '0.06');
        $gcGeneral = $this->generalGcFee('0.003');
        $this->audit($global, '0.05', '0.06', '2026-10-01 09:00:00', 'g');
        $this->audit($gcGeneral, '0.0025', '0.003', '2026-11-01 09:00:00', 'c');

        $this->actingAs($this->fd)->get(self::URL . '/historico')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/CommissionSettingsHistory')
                ->has('audits.data', 2)
                ->where('audits.data.0.change_reason', 'c')
                ->where('audits.data.0.old_value', '0.0025')
                ->where('audits.data.0.new_value', '0.003')
                ->where('audits.data.0.user_name', $this->ceo->name)
                ->where('audits.data.1.change_reason', 'g'));

        $this->actingAs($this->fd)->get(self::URL . '/historico?category=global')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('audits.data', 1)
                ->where('audits.data.0.change_reason', 'g'));

        $this->actingAs($this->fd)->get(self::URL . '/historico?role=CreditTeamManager')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('audits.data', 1)
                ->where('audits.data.0.change_reason', 'c'));
    }

    public function test_the_exception_picker_offers_only_credit_managers(): void
    {
        $gc = $this->userWithRole('CreditTeamManager', 'Gestora Exemplo');
        $this->userWithRole('Consultant', 'Consultor Exemplo');

        $this->actingAs($this->fd)->get(self::URL)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/CommissionSettings')
                ->where('creditManagers', [['id' => $gc->id, 'name' => 'Gestora Exemplo']]));
    }
}
