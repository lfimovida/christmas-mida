<?php

namespace Tests\Concerns;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\RealEstateListingContractRequest;
use App\Models\RealEstateProcess;
use App\Services\DocumentStorageService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

trait MakesClientLinkProcesses
{
    protected function makeCreditProcess(array $attrs = []): Proposal
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Crédito (teste)', 'slug' => 'credito-teste']);
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus;
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create($attrs + [
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $this->ceo->id,
            'stage' => 'Documentos requisitados',
            'priority' => 'media',
            'docs_request_token' => Str::random(64),
            'bank_choice_token' => Str::random(64),
            'docs_request_sent_at' => now(),
        ]);

        $details = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'financing_type' => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        foreach ([['Primeiro', 'antigo@invalid.example', true], ['Segundo', 'segundo@invalid.example', false]] as [$name, $email, $first]) {
            (new AccountHolder)->forceFill([
                'funding_proposal_id' => $details->id,
                'name' => $name,
                'email' => $email,
                'phone_number' => '912345678',
                'first_holder' => $first,
            ])->save();
        }

        return $proposal->fresh();
    }

    protected function holder(Proposal $proposal, bool $first): AccountHolder
    {
        return AccountHolder::where('funding_proposal_id', FundingProposal::where('proposal_id', $proposal->id)->value('id'))
            ->where('first_holder', $first)
            ->firstOrFail();
    }

    protected function signedConsent(Proposal $proposal, AccountHolder $holder): ProposalRgpdConsent
    {
        return ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email' => $holder->email,
            'client_name' => $holder->name,
            'sent_at' => now(),
            'signed_at' => now(),
        ]);
    }

    protected function correctEmail(Proposal $proposal, AccountHolder $holder, string $email)
    {
        return $this->actingAs($this->ceo)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => $holder->name, 'email' => $email, 'phone' => '912345678']
        );
    }

    protected function ownerProcess(): RealEstateProcess
    {
        $process = $this->makeProcess($this->userWithRole('Consultant'), ['stage' => 'Angariação do Imóvel']);
        $this->signRgpd($process);

        return $process->fresh();
    }

    protected function openContract(RealEstateProcess $process): RealEstateListingContractRequest
    {
        $draft = Document::create([
            'name' => 'preparado.pdf', 'path' => 'real-estate-processes/x/preparado.pdf', 'size' => 1, 'url' => '',
            'is_public' => false, 'is_sensitive' => true, 'real_estate_process_id' => $process->id,
        ]);
        Storage::disk(DocumentStorageService::DISK)->put($draft->path, '%PDF-1.4');
        $process->forceFill(['listing_contract_draft_document_id' => $draft->id])->save();

        return RealEstateListingContractRequest::create(['real_estate_process_id' => $process->id, 'sent_at' => now()]);
    }
}
