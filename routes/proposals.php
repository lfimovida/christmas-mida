<?php

use App\Http\Controllers\ProposalsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'proposal'])->group(function () {
    Route::group(['prefix' => 'proposta'], function () {

        Route::post('/go-back', [ProposalsController::class, 'goBack'])->name('proposal.go-back');

        Route::get('/sector-de-negocio', [ProposalsController::class, 'businessSector'])->name('proposal.business-sector');

        Route::post('/sector-de-negocio-post', [ProposalsController::class, 'businessSectorPost'])->name('proposal.business-sector-post');

        Route::get('/info-financiamentos', [ProposalsController::class, 'fundingInformation'])->name('proposal.funding-information');

        Route::get('/primeiro-titular', [ProposalsController::class, 'firstHolder'])->name('proposal.first-holder');

        Route::post('/primeiro-titular-post', [ProposalsController::class, 'firstHolderPost'])->name('proposal.first-holder-post');

        Route::get('/segundo-titular', [ProposalsController::class, 'secondHolder'])->name('proposal.second-holder');

        Route::post('/segundo-titular-post', [ProposalsController::class, 'secondHolderPost'])->name('proposal.second-holder-post');

        Route::get('/tipo-de-seguro', [ProposalsController::class, 'insuranceType'])->name('proposal.insurance-type');

        Route::post('/tipo-de-seguro-post', [ProposalsController::class, 'insuranceTypePost'])->name('proposal.insurance-type-post');

        Route::get('/pergunta-tomador', [ProposalsController::class, 'policyholderQuestion'])->name('proposal.policyholder-question');

        Route::post('/pergunta-tomador-post', [ProposalsController::class, 'policyholderQuestionPost'])->name('proposal.policyholder-question-post');

        Route::get('/tomador', [ProposalsController::class, 'policyholder'])->name('proposal.policyholder');

        Route::post('/tomador-post', [ProposalsController::class, 'policyholderPost'])->name('proposal.policyholder-post');

        Route::get('/primeira-pessoa-segura', [ProposalsController::class, 'firstInsuredPerson'])->name('proposal.first-insured-person');

        Route::post('/primeira-pessoa-segura-post', [ProposalsController::class, 'firstInsuredPersonPost'])->name('proposal.first-insured-person-post');

        Route::get('/segunda-pessoa-segura', [ProposalsController::class, 'secondInsuredPerson'])->name('proposal.second-insured-person');

        Route::post('/segunda-pessoa-segura-post', [ProposalsController::class, 'secondInsuredPersonPost'])->name('proposal.second-insured-person-post');

        Route::get('/terceira-pessoa-segura', [ProposalsController::class, 'thirdInsuredPerson'])->name('proposal.third-insured-person');

        Route::post('/terceira-pessoa-segura', [ProposalsController::class, 'thirdInsuredPersonPost'])->name('proposal.third-insured-person-post');

        Route::get('/quarta-pessoa-segura', [ProposalsController::class, 'forthInsuredPerson'])->name('proposal.fourth-insured-person');

        Route::post('/quarta-pessoa-segura-post', [ProposalsController::class, 'forthInsuredPersonPost'])->name('proposal.fourth-insured-person-post');

        # Seguro de Saúde e hospitalização
        Route::get('/seguro-de-saude-e-hospitalizacao-step-1', [ProposalsController::class, 'healthHospitalizationInsuranceStep1'])->name('proposal.health-hospitalization-insurance-step-1');

        Route::post('/seguro-de-saude-e-hospitalizacao-step-1-post', [ProposalsController::class, 'healthHospitalizationInsuranceStep1Post'])->name('proposal.health-hospitalization-insurance-step-1-post');

        Route::get('/seguro-de-saude-e-hospitalizacao-step-2', [ProposalsController::class, 'healthHospitalizationInsuranceStep2'])->name('proposal.health-hospitalization-insurance-step-2');

        Route::post('/seguro-de-saude-e-hospitalizacao-step-2-post', [ProposalsController::class, 'healthHospitalizationInsuranceStep2Post'])->name('proposal.health-hospitalization-insurance-step-2-post');

        # Seguro de Vida Habitação
        Route::get('/seguro-de-vida-habitacao-step-1', [ProposalsController::class, 'homeLifeInsuranceStep1'])->name('proposal.home-life-insurance-step-1');

        Route::post('/seguro-de-vida-habitacao-step-1-post', [ProposalsController::class, 'homeLifeInsuranceStep1Post'])->name('proposal.home-life-insurance-step-1-post');

        # Seguro de acidentes Pessoais Global
        Route::get('/seguro-de-acidentes-pessoais-step-1', [ProposalsController::class, 'personalAccidentsInsuranceStep1'])->name('proposal.personal-accidents-insurance-step-1');

        Route::post('/seguro-de-acidentes-pessoais-step-1-post', [ProposalsController::class, 'personalAccidentsInsuranceStep1Post'])->name('proposal.personal-accidents-insurance-step-1-post');


        # Seguro de Vida Pleno
        Route::get('/seguro-de-vida-pleno-step-1', [ProposalsController::class, 'fullLifeInsuranceStep1'])->name('proposal.full-life-insurance-step-1');

        Route::post('/seguro-de-vida-pleno-step-1-post', [ProposalsController::class, 'fullLifeInsuranceStep1Post'])->name('proposal.full-life-insurance-step-1-post');

        Route::get('/review', [ProposalsController::class, 'ReviewProposal'])->name('proposal.review');

        Route::get('/detail', [ProposalsController::class, 'DetailProposal'])->name('proposal.details');
    });

});

