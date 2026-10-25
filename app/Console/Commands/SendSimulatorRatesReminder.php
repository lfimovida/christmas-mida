<?php

namespace App\Console\Commands;

use App\Models\GeneralSetting;
use App\Services\CreditSimulatorSettings;
use App\Services\EmailNotificationService;
use Illuminate\Console\Command;

/**
 * LF-1409 — lembrete mensal para rever os valores que os simuladores usam: a
 * Euribor por defeito (Definições Gerais, `vh_default_euribor`), o Imposto do
 * Selo e a TAEG (Definições do Simulador de Crédito). Ninguém é avisado quando
 * a Euribor ou as taxas mudam lá fora; sem isto os simuladores ficam com o
 * valor que alguém lá pôs da última vez.
 *
 * Só monta os valores atuais e entrega-os ao tipo
 * `simulator_rates_monthly_reminder` das Definições de Email — é lá que se liga,
 * desliga e escolhe quem recebe (CEO e Direção Financeira por defeito).
 */
class SendSimulatorRatesReminder extends Command
{
    public const TYPE = 'simulator_rates_monthly_reminder';

    /** O mesmo valor de recurso que o SimulateController usa sem linha guardada. */
    private const EURIBOR_FALLBACK = '2.217';

    private const MONTHS_PT = [
        1 => 'janeiro', 2 => 'fevereiro', 3 => 'março', 4 => 'abril',
        5 => 'maio', 6 => 'junho', 7 => 'julho', 8 => 'agosto',
        9 => 'setembro', 10 => 'outubro', 11 => 'novembro', 12 => 'dezembro',
    ];

    protected $signature = 'reminders:simulator-rates';

    protected $description = 'Lembrete mensal para atualizar a Euribor, a TAEG e o Imposto do Selo dos simuladores (LF-1409)';

    public function handle(): int
    {
        if (! EmailNotificationService::isEnabled(self::TYPE)) {
            $this->info('Lembrete das taxas desligado nas Definições de Email: nada a enviar.');

            return self::SUCCESS;
        }

        $sent = EmailNotificationService::send(self::TYPE, self::currentValues());

        if (! $sent) {
            // Sem destinatários ou falha de transporte: o serviço já deixou o
            // motivo no log. Sai com erro para o agendador o mostrar.
            $this->error('O lembrete das taxas não chegou a nenhum destinatário (ver o log).');

            return self::FAILURE;
        }

        $this->info('Lembrete das taxas enviado.');

        return self::SUCCESS;
    }

    /**
     * Os valores em vigor, já prontos a mostrar (vírgula decimal, sem zeros à
     * direita). Nenhum dado de cliente: só configuração.
     *
     * @return array<string, mixed>
     */
    public static function currentValues(): array
    {
        $simulator = CreditSimulatorSettings::all();
        $selo = is_array($simulator['selo'] ?? null) ? $simulator['selo'] : [];

        return [
            'euribor' => self::percent(GeneralSetting::getValue('vh_default_euribor', self::EURIBOR_FALLBACK)),
            'selo_aquisicao' => self::percent($selo['aquisicao_pct'] ?? null),
            'selo_credito_ate_5_anos' => self::percent($selo['credito_pct_ate_5_anos'] ?? null),
            'selo_credito_5_ou_mais_anos' => self::percent($selo['credito_pct_5_ou_mais_anos'] ?? null),
            // A TAEG é calculada pelo simulador, não escrita à mão: o que se
            // revê é se está ligada e o exemplo representativo que a acompanha.
            'taeg_enabled' => (bool) ($simulator['taeg_enabled'] ?? false),
            'taeg_has_example' => trim((string) ($simulator['taeg_exemplo_representativo'] ?? '')) !== '',
            'month' => self::MONTHS_PT[(int) now('Europe/Lisbon')->month].' de '.now('Europe/Lisbon')->year,
        ];
    }

    private static function percent(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $formatted = rtrim(rtrim(number_format((float) $value, 3, ',', ''), '0'), ',');

        return $formatted.' %';
    }
}
