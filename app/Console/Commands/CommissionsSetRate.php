<?php

namespace App\Console\Commands;

use App\Models\CommissionSetting;
use App\Models\CommissionSettingAudit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * LF-1470 — tornar uma taxa das Definições de Comissões efetiva a partir de
 * uma data passada, de forma auditável.
 *
 * As taxas são históricas: CommissionSetting::getRate() reconstrói a taxa de
 * um mês a partir das linhas de auditoria posteriores ao fim desse mês, e a
 * página das Definições carimba a auditoria com now(). Mudar a taxa hoje na
 * página nunca chega a um mês já fechado (setembro continua a 4 %). Em vez de
 * um «usar taxas atuais» na geração (que reescreveria a história em silêncio),
 * este comando escreve a MESMA alteração que a página escreve — o valor na
 * commission_settings e uma linha commission_setting_audits — com a auditoria
 * datada do início da data efetiva e o motivo a dizer que é retroativa, quando
 * e por quem foi registada.
 *
 * Recusa se a definição já tiver alterações depois da data efetiva (a cadeia
 * de auditoria deixaria de ser coerente) e só grava com --confirm.
 */
class CommissionsSetRate extends Command
{
    protected $signature = 'commissions:set-rate
        {--role= : Papel (ex.: NationalCoordinator)}
        {--category= : Categoria (ex.: global)}
        {--type= : Tipo de seguro (slug, ex.: home-life)}
        {--key= : base_commission ou complementary_commission}
        {--value= : Nova taxa em fração decimal (ex.: 0.05 = 5 %)}
        {--effective= : Data a partir da qual a taxa vale (AAAA-MM-DD, ex.: 2026-09-01)}
        {--by= : Id do utilizador que autoriza (CEO, SuperAdmin ou Diretor Financeiro, como na página)}
        {--reason= : Motivo (opcional)}
        {--dry-run : Mostra o antes/depois sem gravar}
        {--confirm : Grava a alteração}';

    protected $description = 'Torna uma taxa das Definições de Comissões efetiva desde uma data passada, com auditoria (LF-1470)';

    private const RATE_KEYS = ['base_commission', 'complementary_commission'];

    public function handle(): int
    {
        $role = (string) $this->option('role');
        $category = (string) $this->option('category');
        $slug = (string) $this->option('type');
        $key = (string) $this->option('key');
        $value = $this->option('value');
        $dryRun = (bool) $this->option('dry-run');
        $confirm = (bool) $this->option('confirm');

        foreach (['role' => $role, 'category' => $category, 'type' => $slug, 'key' => $key, 'value' => $value, 'effective' => $this->option('effective'), 'by' => $this->option('by')] as $name => $given) {
            if ($given === null || $given === '') {
                $this->error("Falta --{$name}.");
                return self::FAILURE;
            }
        }
        if (! in_array($key, self::RATE_KEYS, true)) {
            $this->error('--key tem de ser base_commission ou complementary_commission.');
            return self::FAILURE;
        }
        // A página aceita qualquer texto; uma taxa tem de ser uma fração entre 0 e 1.
        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 1) {
            $this->error('--value tem de ser uma fração entre 0 e 1 (ex.: 0.05 = 5 %).');
            return self::FAILURE;
        }
        $newValue = (string) $value;

        try {
            $effective = Carbon::createFromFormat('!Y-m-d', (string) $this->option('effective'));
        } catch (\Throwable $e) {
            $effective = false;
        }
        if (! $effective || $effective->format('Y-m-d') !== (string) $this->option('effective')) {
            $this->error('--effective tem de ser uma data AAAA-MM-DD.');
            return self::FAILURE;
        }
        if ($effective->isFuture()) {
            $this->error('--effective não pode estar no futuro: para uma alteração a partir de hoje use a página das Definições.');
            return self::FAILURE;
        }

        // A página só deixa alterar a CEO, SuperAdmin e Diretor Financeiro, e a
        // auditoria exige quem alterou: o mesmo aqui.
        $byUser = User::find((int) $this->option('by'));
        if (! $byUser || ! $byUser->hasAnyRole(['CEO', 'SuperAdmin', 'FinancialDirector'])) {
            $this->error('--by tem de ser o id de um utilizador CEO, SuperAdmin ou Diretor Financeiro.');
            return self::FAILURE;
        }
        $by = $byUser->id;

        if (! $dryRun && ! $confirm) {
            $this->error('Recusado: use --dry-run para ver o antes/depois, ou --confirm para gravar.');
            return self::FAILURE;
        }

        // Como na página: só se altera uma definição que existe (a geral do
        // papel, não uma exceção por utilizador).
        $setting = CommissionSetting::where('category', $category)
            ->where('role', $role)
            ->where('insurance_type_slug', $slug)
            ->where('setting_key', $key)
            ->whereNull('user_id')
            ->first();
        if (! $setting) {
            $this->error("Não existe a definição {$category}/{$role}/{$slug}/{$key}.");
            return self::FAILURE;
        }

        $later = CommissionSettingAudit::where('commission_setting_id', $setting->id)
            ->where('created_at', '>=', $effective)
            ->orderBy('created_at')
            ->get();
        if ($later->isNotEmpty()) {
            $this->error("Recusado: a definição #{$setting->id} já foi alterada depois de {$effective->toDateString()}:");
            foreach ($later as $a) {
                $this->line("  {$a->created_at} · {$a->old_value} → {$a->new_value} · " . ($a->change_reason ?? ''));
            }
            $this->line('Uma alteração retroativa por cima dessas deixaria a história incoerente. Resolva-as primeiro (fale com quem as fez).');
            return self::FAILURE;
        }

        $oldValue = (string) $setting->setting_value;
        $monthBefore = $effective->copy()->subDay();
        $monthOf = $effective->copy()->endOfMonth();

        $this->info("Definição #{$setting->id}: {$category} / {$role} / {$slug} / {$key}");
        $this->line("Valor atual: {$oldValue} · novo: {$newValue} · efetivo desde {$effective->toDateString()}");
        $this->line(sprintf('Antes: %s → %s; %s → %s',
            $monthBefore->toDateString(), $this->rateAt($category, $role, $slug, $key, $monthBefore),
            $monthOf->format('Y-m'), $this->rateAt($category, $role, $slug, $key, $monthOf)));

        if ($oldValue === $newValue) {
            $this->info('Nada a fazer: a taxa já é essa.');
            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->line(sprintf('Depois (previsto): %s → %s; %s → %s',
                $monthBefore->toDateString(), $oldValue, $monthOf->format('Y-m'), $newValue));
            $this->info('--dry-run: nada foi gravado.');
            return self::SUCCESS;
        }

        $reason = trim(($this->option('reason') ?? '') . sprintf(
            ' [retroativo: efetivo desde %s; registado em %s por commissions:set-rate, autorizado por #%d]',
            $effective->toDateString(),
            now()->toDateTimeString(),
            $by
        ));

        DB::transaction(function () use ($setting, $oldValue, $newValue, $by, $reason, $effective) {
            $setting->update([
                'setting_value' => $newValue,
                'updated_by' => $by,
            ]);

            CommissionSettingAudit::create([
                'commission_setting_id' => $setting->id,
                'old_value' => $oldValue,
                'new_value' => $newValue,
                'changed_by' => $by,
                'change_reason' => mb_substr($reason, 0, 500),
                'created_at' => $effective->copy()->startOfDay(),
            ]);
        });

        $this->line(sprintf('Depois: %s → %s; %s → %s',
            $monthBefore->toDateString(), $this->rateAt($category, $role, $slug, $key, $monthBefore),
            $monthOf->format('Y-m'), $this->rateAt($category, $role, $slug, $key, $monthOf)));
        $this->info('Gravado.');

        return self::SUCCESS;
    }

    private function rateAt(string $category, string $role, string $slug, string $key, Carbon $date): string
    {
        return (string) (CommissionSetting::getRate($category, $role, $slug, $key, $date) ?? '—');
    }
}
