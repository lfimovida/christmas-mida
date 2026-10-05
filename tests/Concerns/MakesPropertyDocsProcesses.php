<?php

namespace Tests\Concerns;

use App\Models\AccountHolder;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

/**
 * LF-1460 — um processo de crédito pronto para o cliente escolher o banco
 * (cenário com CGD/BPI e FINEs, como o BankChoiceTest), com a documentação da
 * análise já aprovada e o RGPD assinado por cada titular.
 *
 * Sem Notification::fake(): o registo proposal_email_logs que os testes lêem
 * é escrito pelo listener do NotificationSent (MAIL_MAILER=array).
 */
trait MakesPropertyDocsProcesses
{
    protected User $creditManager;

    protected function setUpPropertyDocs(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        if (! ProposalStatus::where('slug', 'funding-pending-validation')->exists()) {
            (new ProposalStatus())->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);
        Storage::fake('private');

        $this->creditManager = User::factory()->create(['email' => 'super.gc@lfimovida.pt']);
        $this->creditManager->assignRole('CreditManager');
    }

    protected function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    protected function makeProcess(
        string $stage = 'Simulação de Bancos Enviada',
        string $financingType = 'Nova Aquisição',
        bool $consentSigned = true,
        bool $whatsappOptIn = false,
        array $attributes = []
    ): Proposal {
        $proposal = Proposal::create($attributes + [
            'business_sector_id' => 2,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id'         => $this->creditManager->id,
            'stage'              => $stage,
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
            'docs_request_token'   => 'tok' . bin2hex(random_bytes(16)),
            'docs_request_sent_at' => now()->subDays(20),
            'docs_submitted_at'    => now()->subDays(15),
            'docs_approved_at'     => now()->subDays(12),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => $financingType,
            'requested_capital' => 150000,
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Ana Ferreira',
            'email'               => 'ana.ferreira@cliente.test',
            'phone_number'        => '912345678',
            'first_holder'        => true,
            'whatsapp_opt_in'     => $whatsappOptIn,
        ])->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'client_nif'        => '245678913',
            'token'             => 'rgpd' . bin2hex(random_bytes(12)),
            'sent_at'           => now()->subDays(30),
            'signed_at'         => $consentSigned ? now()->subDays(29) : null,
        ])->save();

        foreach (['CGD', 'BPI'] as $bank) {
            FundingSimulationMap::create([
                'proposal_id'    => $proposal->id,
                'scenario_index' => 0,
                'scenario_name'  => 'Cenário 1',
                'bank_name'      => $bank,
                'prestacao'      => '650,00€',
                'duracao'        => '35',
                'seguro_vida'    => '40,00€',
                'multirriscos'   => '20,00€',
            ]);
            BankFine::create(['proposal_id' => $proposal->id, 'bank_name' => $bank, 'path' => 'test/fake-fine.pdf']);
        }

        $proposal->forceFill([
            'bank_choice_token'          => 'choice-' . $proposal->id . str_repeat('x', 40),
            'bank_choice_sent_at'        => now(),
            'bank_choice_scenario_index' => 0,
        ])->save();

        return $proposal->fresh();
    }

    protected function chooseBank(Proposal $proposal, string $bank = 'CGD')
    {
        return $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), ['bank_name' => $bank]);
    }

    protected function propertySlots()
    {
        return FundingRequiredDocument::query()->propertySlots()->get();
    }

    protected function emailLogs(Proposal $proposal, string $typeKey)
    {
        return ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', $typeKey)->get();
    }

    /** A file in a property slot, as the public page stores it. */
    protected function propertyFile(Proposal $proposal, FundingRequiredDocument $slot, array $attributes = []): Document
    {
        $path = "proposals/{$proposal->id}/required_documents/shared/req_{$slot->id}/f" . uniqid() . '.pdf';
        Storage::disk('private')->put($path, 'conteudo');

        return Document::create($attributes + [
            'proposal_id'                  => $proposal->id,
            'funding_required_document_id' => $slot->id,
            'document_type'                => 'funding_required',
            'name'                         => \Illuminate\Support\Str::slug($slot->title) . '.pdf',
            'path'                         => $path,
            'size'                         => 8,
            'is_sensitive'                 => true,
            'submitted_at'                 => now(),
        ]);
    }
}
