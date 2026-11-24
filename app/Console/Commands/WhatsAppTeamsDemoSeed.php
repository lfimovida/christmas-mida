<?php

namespace App\Console\Commands;

use App\Models\House;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Services\TeamWhatsApp\Conversation;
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

    // Números claramente fictícios (900 000 00x, gama sem assinantes) e com o
    // indicativo, que é como o PhoneNumber os aceita (revisão de segurança).
    public const POLICY_PHONE = '+351900000001';

    public const OWNER_PHONE = '+351900000002';

    private function demoPolicyholder(User $user, int $sector, int $typeId): ?int
    {
        $statusId = \Illuminate\Support\Facades\DB::table('proposal_statuses')->where('business_sector_id', $sector)->orderBy('id')->value('id');
        $splittingId = \Illuminate\Support\Facades\DB::table('payment_splittings')->orderBy('id')->value('id');
        if (! $statusId || ! $splittingId) {
            $this->warn('Sem estado de proposta de seguros ou fraccionamento: a apólice fica sem telemóvel.');

            return null;
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($user, $sector, $typeId, $statusId, $splittingId) {
            // The proposal shows up in «Rever» like any other: without a
            // creator its page fails (reviewInsuranceProposal reads
            // creator->supervisor), so it belongs to the --user.
            $proposalId = \Illuminate\Support\Facades\DB::table('proposals')->insertGetId([
                'business_sector_id' => $sector, 'proposal_status_id' => $statusId,
                'creator_id' => $user->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $insuranceProposalId = \Illuminate\Support\Facades\DB::table('insurance_proposals')->insertGetId([
                'proposal_id' => $proposalId, 'insurance_type_id' => $typeId,
                'iban' => 'PT50000000000000000000000', 'payment_splitting_id' => $splittingId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            \Illuminate\Support\Facades\DB::table('policyholders')->insert([
                'insurance_proposal_id' => $insuranceProposalId,
                'name' => self::CLIENT,
                'taxpayer_number' => self::NIF,
                'email' => 'cliente.demo@invalid.example',
                'phone_number' => self::POLICY_PHONE,
                'address' => 'Rua Fictícia 1',
                'zip_code' => '5000-000',
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $proposalId;
        });
    }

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

        // Um tomador fictício com telemóvel, ligado à proposta da própria
        // apólice: é onde o ClientContactResolver vai buscar o contacto (o
        // painel mostra-o mascarado). Sem estado/fraccionamento no catálogo,
        // a apólice fica sem número e o painel di-lo.
        $proposalId = $this->demoPolicyholder($user, (int) $sector, (int) $type->id);

        $policy = Policy::create([
            'proposal_id' => $proposalId,
            'number' => 'DEMO-WA-' . now()->format('YmdHis'),
            'start_date' => now()->subMonths(3)->toDateString(),
            'is_reactivated' => false,
            // 0: a apólice fictícia não mexe na produção nem nas comissões do --user.
            'base_api' => 0,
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
            'owner_phone' => self::OWNER_PHONE,
            'stage' => 'Novo',
            'priority' => 'media',
            'house_id' => $house->id,
            'creator_id' => $user->id,
            'assigned_user_id' => $user->id,
            'supervisor_id' => $user->supervisor_id,
        ]);

        $policyPhone = $proposalId ? self::POLICY_PHONE : null;
        // LF-100389 phase 2: with a proposal, the policy's conversation is the
        // proposal's (shown on both pages).
        $insurance = Conversation::forPolicy($policy);
        TeamWhatsApp::recordOutbound($user, $insurance, $policyPhone,
            'Bom dia! O recibo da sua apólice vence na próxima semana. Quer que lhe envie a referência Multibanco?');
        TeamWhatsApp::recordSimulatedInbound($insurance, $policyPhone,
            'Bom dia, sim por favor. Obrigado!');

        $realEstate = Conversation::forRealEstate($process);
        TeamWhatsApp::recordOutbound($user, $realEstate, self::OWNER_PHONE,
            'Olá! Podemos marcar a visita ao seu apartamento para quinta-feira às 15h?');
        TeamWhatsApp::recordSimulatedInbound($realEstate, self::OWNER_PHONE,
            'Quinta às 15h está ótimo.');

        $this->info('Apólice fictícia: ' . route('proposal.review-policy', ['id' => $policy->id]));
        if ($proposalId) {
            $this->info('Proposta fictícia: ' . route('proposal.review-insurance-specific', ['id' => $proposalId]));
        }
        $this->info('Processo fictício: ' . route('real-estate.process.detail', ['id' => $process->id]));

        return self::SUCCESS;
    }
}
