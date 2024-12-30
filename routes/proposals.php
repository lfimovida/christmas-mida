<?php

use App\Http\Controllers\ProposalsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {

    Route::group(['prefix' => 'proposta'], function () {
        Route::get('/review', [ProposalsController::class, 'ReviewProposal'])->name('proposal.review');

        Route::get('/detail', [ProposalsController::class, 'DetailProposal'])->name('proposal.details');
    });
});
