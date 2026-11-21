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

            // LF-1113 fase 1b — as pessoas de uma proposta de seguro: consentimento RGPD,
            // correção do nome / data de nascimento e leitura do CC (#691). O acesso é
            // decidido nos métodos do controlador (as mesmas regras do detalhe); cada
            // flag desligada responde 404.
            Route::post('/revisao/proposta/seguros/{id}/pessoas/{type}/{personId}/rgpd/reenviar', [\App\Http\Controllers\InsuranceRgpdController::class, 'resend'])
                ->whereNumber(['id', 'personId'])
                ->middleware(['authz:insuranceRgpdResendAccess', 'throttle:insurance-rgpd-resend'])
                ->name('proposal.insurance-rgpd.resend');
            // LF-1773 (A): the team confirms whether it was with Real Vida and the data is erased.
            Route::post('/revisao/proposta/seguros/{id}/rgpd/apagar-dados', [\App\Http\Controllers\InsuranceRgpdController::class, 'confirmErasure'])
                ->whereNumber('id')
                ->middleware(['authz:insuranceRgpdErasureAccess', 'throttle:insurance-rgpd-erase'])
                ->name('proposal.insurance-rgpd.erase');
            Route::post('/revisao/proposta/seguros/{id}/pessoas/{type}/{personId}/corrigir', [\App\Http\Controllers\InsuranceRgpdController::class, 'editPerson'])
                ->whereNumber(['id', 'personId'])
                ->middleware(['authz:insuranceRgpdManageAccess', 'throttle:insurance-person-edit'])
                ->name('proposal.insurance-person.edit');
            Route::post('/revisao/proposta/seguros/{id}/pessoas/{type}/{personId}/cc/{documentId}/extrair', [\App\Http\Controllers\InsuranceRgpdController::class, 'extractCitizenCard'])
                ->whereNumber(['id', 'personId', 'documentId'])
                ->middleware(['authz:insuranceCitizenCardContext', 'throttle:citizen-card-extract', \App\Http\Middleware\CitizenCardPrivacy::class])
                ->name('proposal.insurance-cc-ocr.extract');
            Route::post('/revisao/proposta/seguros/{id}/pessoas/{type}/{personId}/cc/{documentId}/confirmar', [\App\Http\Controllers\InsuranceRgpdController::class, 'confirmCitizenCard'])
                ->whereNumber(['id', 'personId', 'documentId'])
                ->middleware(['authz:insuranceCitizenCardContext', \App\Http\Middleware\CitizenCardPrivacy::class])
                ->name('proposal.insurance-cc-ocr.confirm');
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
