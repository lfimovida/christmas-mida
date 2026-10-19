<?php

namespace App\Console\Commands;

use App\Models\MidaMeeting;
use App\Services\MidaMeet\Finance\MeetingFinance;
use Illuminate\Console\Command;

class EstimateMidaMeetingCosts extends Command
{
    protected $signature = 'mida-meetings:estimate-costs';

    protected $description = 'Retomar snapshots financeiros pendentes a partir da utilização já guardada, sem chamar fornecedores';

    public function handle(MeetingFinance $finance): int
    {
        $failed = 0;
        MidaMeeting::query()->whereNull('data_purged_at')->whereNotNull('usage')->eachById(function ($meeting) use ($finance, &$failed) {
            try {
                $finance->capture($meeting);
            } catch (\Throwable) {
                $failed++;
            }
        });
        $this->info("Cálculos financeiros pendentes: {$failed}");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
