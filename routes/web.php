<?php

use App\Http\Controllers\HomepageController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProposalsController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Auth::check() ? redirect('homepage'): Inertia::render('Welcome');
});

Route::get('/homepage', HomepageController::class)->middleware(['auth', 'verified'])->name('homepage');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');


    Route::group(['prefix' => 'proposals'], function () {
        Route::get('/business-sector', [ProposalsController::class, 'businessSector'])->name('proposals.business-sector');

        Route::post('/business-sector-post', [ProposalsController::class, 'businessSectorPost'])->name('proposals.business-sector-post');

        Route::get('/insurance-type', [ProposalsController::class, 'insuranceType'])->name('proposals.insurance-type');

        Route::post('/insurance-type-post', [ProposalsController::class, 'insuranceTypePost'])->name('proposals.insurance-type-post');

        Route::get('/policyholder-question', [ProposalsController::class, 'policyholderQuestion'])->name('proposals.policyholder-question');

        Route::post('/policyholder-question-post', [ProposalsController::class, 'policyholderQuestionPost'])->name('proposals.policyholder-question-post');

        Route::get('/policyholder', [ProposalsController::class, 'policyholder'])->name('proposals.policyholder');


        Route::post('/policyholder-post', [ProposalsController::class, 'policyholderPost'])->name('proposals.policyholder-post');

        Route::get('/first-insured-person', [ProposalsController::class, 'firstInsuredPerson'])->name('proposals.first-insured-person');

        Route::post('/first-insured-person-post', [ProposalsController::class, 'firstInsuredPersonPost'])->name('proposals.first-insured-person-post');

        Route::get('/second-insured-person', [ProposalsController::class, 'secondInsuredPerson'])->name('proposals.second-insured-person');

        Route::post('/second-insured-person-post', [ProposalsController::class, 'secondInsuredPersonPost'])->name('proposals.second-insured-person-post');

        Route::get('/third-insured-person', [ProposalsController::class, 'thirdInsuredPerson'])->name('proposals.third-insured-person');

        Route::post('/third-insured-person-post', [ProposalsController::class, 'thirdInsuredPersonPost'])->name('proposals.third-insured-person-post');

        Route::get('/forth-insured-person', [ProposalsController::class, 'forthInsuredPerson'])->name('proposals.forth-insured-person');

        Route::post('/forth-insured-person-post', [ProposalsController::class, 'forthInsuredPersonPost'])->name('proposals.forth-insured-person-post');


        Route::get('/health-hospitalization-insurance-step-1', [ProposalsController::class, 'healthHospitalizationInsuranceStep1'])->name('proposals.health-hospitalization-insurance-step-1');

        Route::post('/health-hospitalization-insurance-step-1-post', [ProposalsController::class, 'healthHospitalizationInsuranceStep1Post'])->name('proposals.health-hospitalization-insurance-step-1-post');
    });
});

require __DIR__ . '/auth.php';
