<?php

use App\Http\Controllers\ProposalsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {

    Route::group(['prefix' => 'proposta'], function () {
        Route::get('/revisao', [ProposalsController::class, 'reviewProposals'])->name('proposal.review');

        Route::get('/revisao/proposta/seguros/{id}', [ProposalsController::class, 'reviewInsuranceProposal'])->name('proposal.review-insurance-specific');

        Route::post('/revisao/proposta/seguros/{id}', [ProposalsController::class, 'reviewInsuranceProposalPost'])->name('proposal.review-insurance-specific-post');

        Route::get('/revisao/proposta/financiamentos/{id}', [ProposalsController::class, 'reviewFundingProposal'])->name('proposal.review-funding-specific');

        Route::post('/revisao/proposta/financiamentos/{id}', [ProposalsController::class, 'reviewFundingProposalPost'])->name('proposal.review-funding-specific-post');
    });
});
