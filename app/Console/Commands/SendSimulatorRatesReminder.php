<?php

namespace App\Console\Commands;

use App\Models\GeneralSetting;
use App\Models\ReminderLog;
use App\Services\CreditSimulatorSettings;
use App\Services\EmailNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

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

    /** A linha do mês no reminder_logs (ver handle()). */
    public const LEDGER_TYPE = 'simulator_rates';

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

        // Um lembrete por mês, mesmo com uma corrida à mão ou um segundo
        // agendador: a linha do mês no reminder_logs (como os aniversários) é
        // verificada e escrita sob um cache lock. O índice único da tabela não
        // chega: recipient_user_id é NULL aqui e o MySQL deixa repetir NULLs.
        // A linha só fica gravada se o envio sair — senão a corrida seguinte
        // tenta de novo.
        $month = now('Europe/Lisbon')->startOfMonth()->toDateString();
        $lock = Cache::lock('reminders:simulator-rates:'.$month, 300);
        if (! $lock->get()) {
            $this->info('Outra corrida do lembrete das taxas está a decorrer: nada a enviar.');

            return self::SUCCESS;
        }

        try {
            $alreadySent = ReminderLog::where('reminder_type', self::LEDGER_TYPE)
                ->whereDate('occurrence_date', $month)
                ->whereNotNull('sent_at')
                ->exists();
            if ($alreadySent) {
                $this->info('O lembrete das taxas deste mês já foi enviado: nada a enviar.');

                return self::SUCCESS;
            }

            $sent = EmailNotificationService::send(self::TYPE, self::currentValues());

            if (! $sent) {
                // Sem destinatários ou falha de transporte: o serviço já deixou
                // o motivo no log. Sai com erro para o agendador o mostrar.
                $this->error('O lembrete das taxas não chegou a nenhum destinatário (ver o log).');

                return self::FAILURE;
            }

            ReminderLog::create([
                'reminder_type' => self::LEDGER_TYPE,
                'recipient_user_id' => null,
                'client_nif' => null,
                'occurrence_date' => $month,
                'offset_days' => 0,
                'sent_at' => now(),
            ]);
        } finally {
            $lock->release();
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
        $rates = (array) config('credit_simulator.rates', []);

        return [
            'euribor' => self::percent(GeneralSetting::getValue('vh_default_euribor', self::EURIBOR_FALLBACK)),
            'selo_aquisicao' => self::percent($selo['aquisicao_pct'] ?? null),
            'selo_credito_ate_5_anos' => self::percent($selo['credito_pct_ate_5_anos'] ?? null),
            'selo_credito_5_ou_mais_anos' => self::percent($selo['credito_pct_5_ou_mais_anos'] ?? null),
            // A TAEG é calculada pelo simulador, não escrita à mão: o que se
            // revê é se está ligada e o exemplo representativo que a acompanha.
            'taeg_enabled' => (bool) ($simulator['taeg_enabled'] ?? false),
            'taeg_has_example' => trim((string) ($simulator['taeg_exemplo_representativo'] ?? '')) !== '',
            // Simulador de crédito: Euribor, spread e TAN vêm de
            // config/credit_simulator.php (rates), sem página que as edite —
            // muda-as a equipa técnica no servidor. Só os valores saem daqui.
            'credito_euribor_6m' => self::percent($rates['euribor_6m'] ?? null),
            'credito_euribor_12m' => self::percent($rates['euribor_12m'] ?? null),
            'credito_spread' => self::percent($rates['spread'] ?? null),
            'credito_tan_fixa' => self::percent($rates['fixa_tan'] ?? null),
            'credito_tan_mista' => self::percent($rates['mista_tan_fixa'] ?? null),
            'credito_mista_anos' => isset($rates['mista_anos_fixos']) ? (int) $rates['mista_anos_fixos'] : null,
            'month' => self::MONTHS_PT[(int) now('Europe/Lisbon')->month].' de '.now('Europe/Lisbon')->year,
        ];
    }

    private static function percent(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $formatted = rtrim(rtrim(number_format((float) $value, 3, ',', ''), '0'), ',');

        // Non-breaking space: on a phone a plain one let the «%» wrap alone.
        return $formatted."\u{00A0}%";
    }
}
