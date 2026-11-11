<?php

namespace App\Console\Commands;

use App\Models\House;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use Illuminate\Console\Command;

/**
 * LF-100389 (fase 1) — dados FICTÍCIOS para a demonstração do WhatsApp das
 * equipas: uma apólice e um processo de imobiliário de um cliente inventado,
 * cada um com uma conversa curta nos dois sentidos (tudo «Simulação — não
 * enviado»). Recusa-se em produção. Não toca em nenhum registo existente.
 *
 *   php artisan whatsapp-teams:demo-seed --user=<email do responsável>
 */
class WhatsAppTeamsDemoSeed extends Command
{
    protected $signature = 'whatsapp-teams:demo-seed {--user= : email do utilizador dono da apólice e responsável do processo}';

    protected $description = 'LF-100389: cria uma apólice e um processo de imobiliário fictícios com uma conversa WhatsApp simulada (nunca em produção)';

    public const CLIENT = 'Cliente Demonstração (fictício)';

    public const NIF = '123456780';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Recusado: nunca em produção.');

            return self::FAILURE;
        }

        $user = User::where('email', (string) $this->option('user'))->first();
        if (! $user) {
            $this->error('Indique --user=<email> de um utilizador existente.');

            return self::FAILURE;
        }

        $sector = \App\Models\BusinessSector::where('slug', 'insurances')->value('id') ?? 1;
        $type = InsuranceType::where('business_sector_id', $sector)->orderBy('id')->first();
        $status = PolicyStatus::where('slug', 'active')->first();
        if (! $type || ! $status) {
            $this->error('Falta um tipo de seguro (sector 1) ou o estado «active».');

            return self::FAILURE;
        }

        $policy = Policy::create([
            'number' => 'DEMO-WA-' . now()->format('YmdHis'),
            'start_date' => now()->subMonths(3)->toDateString(),
            'is_reactivated' => false,
            'base_api' => 300,
            'complementary_api' => 0,
            'holder_name' => self::CLIENT,
            // NIF que ninguém tem: dígito de controlo errado (o certo é 9). O
            // painel procura o contacto pelo NIF, e o 999999990 («consumidor
            // final») podia apanhar uma pessoa real.
            'taxpayer_number' => self::NIF,
            'insurance_type_id' => $type->id,
            'policy_status_id' => $status->id,
            'user_id' => $user->id,
        ]);

        $house = House::create([
            'listing_type' => 'buy',
            'location' => 'Rua Fictícia 1 (demonstração)',
            'city' => 'Vila Real',
            'district' => 'Vila Real',
            'property_type' => 'Apartamento T2',
            'price' => 150000,
            'bedrooms' => 2,
            'bathrooms' => 1,
            'area' => 80,
            'status' => 'pending',
            'is_active' => false,
        ]);
        $process = RealEstateProcess::create([
            'owner_name' => self::CLIENT,
            'owner_email' => null,
            'owner_phone' => '912000000',
            'stage' => 'Novo',
            'priority' => 'media',
            'house_id' => $house->id,
            'creator_id' => $user->id,
            'assigned_user_id' => $user->id,
            'supervisor_id' => $user->supervisor_id,
        ]);

        TeamWhatsApp::recordOutbound($user, 'seguros', TeamWhatsApp::SUBJECT_POLICY, (int) $policy->id, null,
            'Bom dia! O recibo da sua apólice vence na próxima semana. Quer que lhe envie a referência Multibanco?');
        TeamWhatsApp::recordSimulatedInbound('seguros', TeamWhatsApp::SUBJECT_POLICY, (int) $policy->id, null,
            'Bom dia, sim por favor. Obrigado!');

        TeamWhatsApp::recordOutbound($user, 'imobiliario', TeamWhatsApp::SUBJECT_REAL_ESTATE, (int) $process->id, '+351912000000',
            'Olá! Podemos marcar a visita ao seu apartamento para quinta-feira às 15h?');
        TeamWhatsApp::recordSimulatedInbound('imobiliario', TeamWhatsApp::SUBJECT_REAL_ESTATE, (int) $process->id, '+351912000000',
            'Quinta às 15h está ótimo.');

        $this->info('Apólice fictícia: ' . route('proposal.review-policy', ['id' => $policy->id]));
        $this->info('Processo fictício: ' . route('real-estate.process.detail', ['id' => $process->id]));

        return self::SUCCESS;
    }
}
