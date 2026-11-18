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

            // LF-1773 — «Alterar» the client's contact authorisation, at the client's request.
            Route::post('/revisao/apolice/{id}/autorizacao-contacto', [\App\Http\Controllers\ContactConsentController::class, 'updateForPolicy'])
                ->whereNumber('id')
                ->middleware('authz:policyWritableBy')
                ->name('proposal.policy-contact-consent');

            Route::get('/revisao/proposta/seguros/{id}', [ProposalsController::class, 'reviewInsuranceProposal'])->name('proposal.review-insurance-specific');

            Route::post('/revisao/proposta/seguros/{id}', [ProposalsController::class, 'reviewInsuranceProposalPost'])->middleware('authz:getRoleNames')->name('proposal.review-insurance-specific-post');

            // LF-1773 — «Alterar» the client's contact authorisation on the proposal page.
            Route::post('/revisao/proposta/seguros/{id}/autorizacao-contacto', [\App\Http\Controllers\ContactConsentController::class, 'updateForProposal'])
                ->whereNumber('id')
                ->middleware('authz:proposalWritableBy')
                ->name('proposal.insurance-contact-consent');

            Route::delete('/revisao/proposta/seguros/{id}', [ProposalsController::class, 'deleteInsuranceProposal'])->middleware('authz:getRoleNames')->name('proposal.delete-insurance');

            Route::post('/revisao/proposta/seguros/{id}/cancelar', [ProposalsController::class, 'cancelInsuranceProposal'])->middleware('authz:getRoleNames')->name('proposal.cancel');
            Route::post('/revisao/proposta/seguros/{id}/reativar', [ProposalsController::class, 'reactivateInsuranceProposal'])->middleware('authz:getRoleNames')->name('proposal.reactivate');
        });

        Route::patch('/propostas/{id}/atribuir', [ProposalsController::class, 'updateAssignment'])
            // LF-1374 — coordinators out: read-only on this page (ProcessAssignmentService::REASSIGN_ROLES).
            ->middleware('role:CreditManager,CEO,JuniorDistrictDirector,TeamDirector')
            ->name('proposals.update-assignment');

        Route::get('/revisao/proposta/financiamentos/{id}', [ProposalsController::class, 'reviewFundingProposal'])->name('proposal.review-funding-specific');

        // LF-100159 — estas duas SÃO verificações de cargo, mas NÃO foram
        // subidas para a rota de propósito: o controlador decide com
        // `getRoleNames()->first()`, que é MAIS restrito do que um `role:`
        // (recusa quem tenha o cargo em segundo lugar). Trocá-lo por `role:`
        // alargaria o acesso — POST admite CreditManager/AdministrativeCoordinator,
        // DELETE só o CEO — e isso é uma decisão do LF-100140, não deste PR.
        // Ficam declaradas com `authz:` para aparecerem no `route:list`; a
        // declaração é fraca (só garante que a leitura do cargo não desaparece
        // do método) e desaparece quando o LF-100140 as normalizar.
        Route::post('/revisao/proposta/financiamentos/{id}', [ProposalsController::class, 'reviewFundingProposalPost'])->middleware('authz:getRoleNames')->name('proposal.review-funding-specific-post');

        Route::delete('/revisao/proposta/financiamentos/{id}', [ProposalsController::class, 'deleteFundingProposal'])->middleware('authz:getRoleNames')->name('proposal.delete-funding');
    });
});
