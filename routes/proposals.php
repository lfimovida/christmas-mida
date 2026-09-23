<?php

use App\Http\Controllers\ProposalsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {

    Route::group(['prefix' => 'proposta'], function () {
        // Insurance (seguros) review surfaces — walled off from credit-only users.
        // Funding (financiamentos) routes below intentionally stay open to them.
        Route::middleware('insurance.access')->group(function () {
            Route::get('/revisao', [ProposalsController::class, 'reviewProposals'])->name('proposal.review');

            Route::get('/revisao/apolice/{id}', [ProposalsController::class, 'reviewPolicy'])->name('proposal.review-policy');

            Route::get('/revisao/proposta/seguros/{id}', [ProposalsController::class, 'reviewInsuranceProposal'])->name('proposal.review-insurance-specific');

            Route::post('/revisao/proposta/seguros/{id}', [ProposalsController::class, 'reviewInsuranceProposalPost'])->name('proposal.review-insurance-specific-post');

            Route::delete('/revisao/proposta/seguros/{id}', [ProposalsController::class, 'deleteInsuranceProposal'])->name('proposal.delete-insurance');

            Route::post('/revisao/proposta/seguros/{id}/cancelar', [ProposalsController::class, 'cancelInsuranceProposal'])->name('proposal.cancel');
            Route::post('/revisao/proposta/seguros/{id}/reativar', [ProposalsController::class, 'reactivateInsuranceProposal'])->name('proposal.reactivate');
        });

        Route::patch('/propostas/{id}/atribuir', [ProposalsController::class, 'updateAssignment'])
            // LF-1374 — coordinators out: read-only on this page (ProcessAssignmentService::REASSIGN_ROLES).
            ->middleware('role:CreditManager,CEO,JuniorDistrictDirector,TeamDirector')
            ->name('proposals.update-assignment');

        Route::get('/revisao/proposta/financiamentos/{id}', [ProposalsController::class, 'reviewFundingProposal'])->name('proposal.review-funding-specific');

        Route::post('/revisao/proposta/financiamentos/{id}', [ProposalsController::class, 'reviewFundingProposalPost'])->name('proposal.review-funding-specific-post');

        Route::delete('/revisao/proposta/financiamentos/{id}', [ProposalsController::class, 'deleteFundingProposal'])->name('proposal.delete-funding');
    });
});
