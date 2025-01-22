<?php

use App\Http\Controllers\ProposalsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {

    Route::group(['prefix' => 'proposta'], function () {
        Route::get('/revisao', [ProposalsController::class, 'reviewProposals'])->name('proposal.review');

        Route::get('/revisao/{id}', [ProposalsController::class, 'reviewProposal'])->name('proposal.review-specific');
    });
});
