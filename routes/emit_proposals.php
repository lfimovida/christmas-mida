<?php

use App\Http\Controllers\ProposalEmissionController;
use App\Http\Controllers\InsuranceProposalEmissionController;
use App\Http\Controllers\InsuranceProposal2Controller;
use App\Http\Controllers\FundingProposalEmissionController;
use App\Http\Controllers\CCDocumentController;
use App\Http\Controllers\EmissionCitizenCardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'proposal'])->group(function () {

    Route::group(['prefix' => 'proposta'], function () {

        Route::get('/sector-de-negocio', [ProposalEmissionController::class, 'businessSector'])->name('proposal.business-sector');

        // Revisão adversarial do LF-100159 — este passo NÃO é "o rascunho da
        // própria sessão": escreve `proposal.creator_id`, a chave que os dois
        // controladores de emissão copiam para `proposals.creator_id`. Decide
        // a autoria da proposta (e a comissão), por isso saiu da lista de
        // exceções e passa a declarar a guarda que a decide.

        Route::post('/sector-de-negocio-post', [ProposalEmissionController::class, 'businessSectorPost'])->name('proposal.business-sector-post');

        Route::get('/resetar-e-redirecionar', [ProposalEmissionController::class, 'resetProposalAndRedirect'])->name('proposal.reset-and-redirect');

        Route::group(['prefix' => 'financiamentos'], function () {

            // Shortcut for the credit roles: seeds the wizard session with the
            // funding sector and jumps straight to the first holder (LF-148).
            Route::get('/iniciar', [ProposalEmissionController::class, 'startFunding'])->name('proposal.start-funding');

            Route::get('/primeiro-titular', [FundingProposalEmissionController::class, 'firstHolder'])->name('proposal.first-holder');

            Route::post('/primeiro-titular-post', [FundingProposalEmissionController::class, 'firstHolderPost'])->name('proposal.first-holder-post');

            Route::get('/segundo-titular', [FundingProposalEmissionController::class, 'secondHolder'])->name('proposal.second-holder');

            Route::post('/segundo-titular-post', [FundingProposalEmissionController::class, 'secondHolderPost'])->name('proposal.second-holder-post');

            Route::get('/dados-financiamento', [FundingProposalEmissionController::class, 'fundingDetails'])->name('proposal.funding-details');
            Route::post('/dados-financiamento-post', [FundingProposalEmissionController::class, 'fundingDetailsPost'])->name('proposal.funding-details-post');

            Route::get('/carregar-cc', [FundingProposalEmissionController::class, 'fundingCCUpload'])->name('proposal.funding-cc-upload');

            Route::get('/emitir', [FundingProposalEmissionController::class, 'emit'])->name('proposal.funding-emit');

            Route::post('/emitir-post', [FundingProposalEmissionController::class, 'emitPost'])->name('proposal.funding-emit-post');
        });

        // LF-1694 — proposta de seguro 2.0 (INSURANCE_PROPOSAL_2_ENABLED; 404
        // com a flag desligada). A entrada semeia a sessão, por isso fica fora
        // da guarda dos passos (uma sessão de financiamento recomeça aqui).
        Route::get('/seguros/iniciar', [InsuranceProposal2Controller::class, 'start'])->name('proposal.insurance.start');

        Route::group(['prefix' => 'seguros', 'middleware' => \App\Http\Middleware\EnsureInsuranceStepPrerequisites::class], function () {
            Route::get('/tipo', [InsuranceProposal2Controller::class, 'type'])->name('proposal.insurance.type');
            Route::post('/tipo', [InsuranceProposal2Controller::class, 'typePost'])->middleware('authz:assertCanIssueAs')->name('proposal.insurance.type-post');
            Route::get('/tomador-2', [InsuranceProposal2Controller::class, 'holder'])->name('proposal.insurance.holder');
            Route::post('/tomador-2', [InsuranceProposal2Controller::class, 'holderPost'])->name('proposal.insurance.holder-post');
        });

        // LF-100707 — a step whose earlier steps are not in the session goes
        // back to the first missing one instead of a 500.
        Route::group(['prefix' => 'seguros', 'middleware' => \App\Http\Middleware\EnsureInsuranceStepPrerequisites::class], function () {
            Route::get('/tipo-de-seguro', [InsuranceProposalEmissionController::class, 'insuranceType'])->name('proposal.insurance-type');

            Route::post('/tipo-de-seguro-post', [InsuranceProposalEmissionController::class, 'insuranceTypePost'])->name('proposal.insurance-type-post');

            Route::get('/pergunta-tomador', [InsuranceProposalEmissionController::class, 'policyholderQuestion'])->name('proposal.policyholder-question');

            Route::post('/pergunta-tomador-post', [InsuranceProposalEmissionController::class, 'policyholderQuestionPost'])->name('proposal.policyholder-question-post');

            Route::get('/tomador', [InsuranceProposalEmissionController::class, 'policyholder'])->name('proposal.policyholder');

            Route::post('/tomador-post', [InsuranceProposalEmissionController::class, 'policyholderPost'])->name('proposal.policyholder-post');

            Route::get('/primeira-pessoa-segura', [InsuranceProposalEmissionController::class, 'firstInsuredPerson'])->name('proposal.first-insured-person');

            Route::post('/primeira-pessoa-segura-post', [InsuranceProposalEmissionController::class, 'firstInsuredPersonPost'])->name('proposal.first-insured-person-post');

            Route::get('/segunda-pessoa-segura', [InsuranceProposalEmissionController::class, 'secondInsuredPerson'])->name('proposal.second-insured-person');

            Route::post('/segunda-pessoa-segura-post', [InsuranceProposalEmissionController::class, 'secondInsuredPersonPost'])->name('proposal.second-insured-person-post');

            Route::get('/terceira-pessoa-segura', [InsuranceProposalEmissionController::class, 'thirdInsuredPerson'])->name('proposal.third-insured-person');

            Route::post('/terceira-pessoa-segura', [InsuranceProposalEmissionController::class, 'thirdInsuredPersonPost'])->name('proposal.third-insured-person-post');

            Route::get('/quarta-pessoa-segura', [InsuranceProposalEmissionController::class, 'forthInsuredPerson'])->name('proposal.fourth-insured-person');

            Route::post('/quarta-pessoa-segura-post', [InsuranceProposalEmissionController::class, 'forthInsuredPersonPost'])->name('proposal.fourth-insured-person-post');

            # Seguro de Saúde e hospitalização
            Route::get('/seguro-de-saude-e-hospitalizacao-step-1', [InsuranceProposalEmissionController::class, 'healthHospitalizationInsuranceStep1'])->name('proposal.health-hospitalization-insurance-step-1');

            Route::post('/seguro-de-saude-e-hospitalizacao-step-1-post', [InsuranceProposalEmissionController::class, 'healthHospitalizationInsuranceStep1Post'])->name('proposal.health-hospitalization-insurance-step-1-post');

            Route::get('/seguro-de-saude-e-hospitalizacao-step-2', [InsuranceProposalEmissionController::class, 'healthHospitalizationInsuranceStep2'])->name('proposal.health-hospitalization-insurance-step-2');

            Route::post('/seguro-de-saude-e-hospitalizacao-step-2-post', [InsuranceProposalEmissionController::class, 'healthHospitalizationInsuranceStep2Post'])->name('proposal.health-hospitalization-insurance-step-2-post');

            # Seguro de Vida Habitação
            Route::get('/seguro-de-vida-habitacao-step-1', [InsuranceProposalEmissionController::class, 'homeLifeInsuranceStep1'])->name('proposal.home-life-insurance-step-1');

            Route::post('/seguro-de-vida-habitacao-step-1-post', [InsuranceProposalEmissionController::class, 'homeLifeInsuranceStep1Post'])->name('proposal.home-life-insurance-step-1-post');

            # Seguro de acidentes Pessoais Global
            Route::get('/seguro-de-acidentes-pessoais-step-1', [InsuranceProposalEmissionController::class, 'personalAccidentsInsuranceStep1'])->name('proposal.personal-accidents-insurance-step-1');

            Route::post('/seguro-de-acidentes-pessoais-step-1-post', [InsuranceProposalEmissionController::class, 'personalAccidentsInsuranceStep1Post'])->name('proposal.personal-accidents-insurance-step-1-post');


            # Seguro de Vida Pleno
            Route::get('/seguro-de-vida-pleno-step-1', [InsuranceProposalEmissionController::class, 'fullLifeInsuranceStep1'])->name('proposal.full-life-insurance-step-1');

            Route::post('/seguro-de-vida-pleno-step-1-post', [InsuranceProposalEmissionController::class, 'fullLifeInsuranceStep1Post'])->name('proposal.full-life-insurance-step-1-post');

            Route::get('/carregar-cc', [InsuranceProposalEmissionController::class, 'insuranceCCUpload'])->name('proposal.insurance-cc-upload');

            Route::post('/submeter', [InsuranceProposalEmissionController::class, 'insuranceSubmit'])->name('proposal.insurance-submit');
        });

        // LF-324 — rascunhos na conta do utilizador (proposal_drafts): só o dono
        // os lista, retoma ou apaga (findOwnDraft: o de outra pessoa é um 404).
        // Gravar lê a sessão do servidor; importar traz um rascunho antigo do
        // localStorage e passa pela regra de autoria, como retomar.
        Route::get('/rascunhos', [ProposalEmissionController::class, 'drafts'])->name('proposal.drafts');
        Route::post('/rascunhos', [ProposalEmissionController::class, 'storeDraft'])->middleware('throttle:proposal-drafts-store')->name('proposal.drafts.store');
        Route::post('/rascunhos/importar', [ProposalEmissionController::class, 'importDraft'])->middleware(['authz:normalisedCreator', 'throttle:proposal-drafts-import'])->name('proposal.drafts.import');
        Route::post('/rascunhos/{draft}/continuar', [ProposalEmissionController::class, 'restoreDraft'])->whereNumber('draft')->middleware('authz:findOwnDraft,normalisedCreator')->name('proposal.restore-draft');
        Route::delete('/rascunhos/{draft}', [ProposalEmissionController::class, 'destroyDraft'])->whereNumber('draft')->middleware('authz:findOwnDraft')->name('proposal.drafts.destroy');

        // CC Document upload routes
        Route::post('/upload-cc', [CCDocumentController::class, 'uploadDuringCreation'])->name('proposal.upload-cc');
        Route::delete('/delete-cc', [CCDocumentController::class, 'deleteDuringCreation'])->name('proposal.delete-cc');
        // LF-1591 — o CC de um titular cujos dados mudaram demais: mantém ou remove.
        Route::post('/confirmar-cc-titular', [CCDocumentController::class, 'confirmFundingHolderDocuments'])->name('proposal.funding-cc-confirm');

        // LF-1556 — o CC como primeiro passo de cada pessoa (com a leitura ativa).
        Route::post('/cc-primeiro/ler', [EmissionCitizenCardController::class, 'read'])->middleware('throttle:emission-cc-first-read')->name('proposal.cc-first.read');
        Route::delete('/cc-primeiro', [EmissionCitizenCardController::class, 'discard'])->name('proposal.cc-first.discard');

        // LF-249 — secção exclusiva "Documento Importante" na emissão (single slot).
        Route::post('/upload-documento-importante', [CCDocumentController::class, 'uploadImportantDuringCreation'])->name('proposal.upload-important-doc');
        Route::delete('/delete-documento-importante', [CCDocumentController::class, 'deleteImportantDuringCreation'])->name('proposal.delete-important-doc');
    });
});
