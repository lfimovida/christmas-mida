<?php

use App\Http\Controllers\StaffController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'staff.access'])->group(function () {
    Route::group(['prefix' => 'equipa'], function () {
        Route::get('/', [StaffController::class, 'index'])->name('staff');
        Route::get('/criar', [StaffController::class, 'create'])->name('staff.create');
        Route::post('/criar', [StaffController::class, 'store'])->name('staff.store');
        // LF-1394 — alteração em massa de cargo/supervisor. Antes das rotas
        // /{id}: o POST /{id} apanhava «alteracao-em-massa» como id.
        Route::post('/alteracao-em-massa', [StaffController::class, 'bulkUpdate'])->name('staff.bulk-update');
        Route::get('/{id}/editar', [StaffController::class, 'edit'])->name('staff.edit');
        Route::put('/{id}', [StaffController::class, 'update'])->name('staff.update');
        Route::patch('/{id}', [StaffController::class, 'update'])->name('staff.update');
        Route::post('/{id}', [StaffController::class, 'update'])->name('staff.update');
        // LF-1411 — «já fez o curso PDEADS»
        Route::put('/{id}/curso-pdeads', [StaffController::class, 'updatePdeadsCourse'])->name('staff.pdeads-course.update');
        // LF-1393 — «recebe comissões» / «recebe salário» (CEO + Direção Financeira)
        Route::put('/{id}/interruptores-pagamento', [StaffController::class, 'updatePayFlag'])->name('staff.pay-flags.update');
        Route::post('/{id}/arquivar', [StaffController::class, 'archive'])->name('staff.archive');
        // LF-100154 — o CEO/SuperAdmin marca o email de alguém como verificado
        // (o caminho de volta de quem ficou por verificar).
        Route::post('/{id}/email-verificado', [StaffController::class, 'markEmailVerified'])->name('staff.email-verified');
        
        // Role history management
        Route::post('/{id}/historico-cargos', [StaffController::class, 'storeRoleHistory'])->name('staff.role-history.store');
        Route::put('/{id}/historico-cargos/{historyId}', [StaffController::class, 'updateRoleHistory'])->name('staff.role-history.update');
        Route::delete('/{id}/historico-cargos/{historyId}', [StaffController::class, 'destroyRoleHistory'])->name('staff.role-history.destroy');
        
        // Threshold history management
        Route::put('/{id}/historico-limites/{historyId}', [StaffController::class, 'updateThresholdHistory'])->name('staff.threshold-history.update');
        Route::delete('/{id}/historico-limites/{historyId}', [StaffController::class, 'destroyThresholdHistory'])->name('staff.threshold-history.destroy');
    });

});

