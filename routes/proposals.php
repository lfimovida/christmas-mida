<?php

use App\Http\Controllers\ProposalsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {

    Route::group(['prefix' => 'proposta'], function () {
        Route::get('/revisao', [ProposalsController::class, 'reviewProposals'])->name('proposal.review');

        Route::get('/revisao/proposta/{id}', [ProposalsController::class, 'reviewProposal'])->name('proposal.review-specific');

        Route::post('/revisao/proposta/{id}', [ProposalsController::class, 'reviewProposalPost'])->name('proposal.review-specific-post');
    });
});
