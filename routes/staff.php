<?php

use App\Http\Controllers\StaffController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'staff.access'])->group(function () {
    Route::group(['prefix' => 'equipa'], function () {
        Route::get('/', [StaffController::class, 'index'])->name('staff');
        Route::get('/criar', [StaffController::class, 'create'])->name('staff.create');
        Route::post('/criar', [StaffController::class, 'store'])->name('staff.store');
        Route::get('/{id}/editar', [StaffController::class, 'edit'])->name('staff.edit');
        Route::put('/{id}', [StaffController::class, 'update'])->name('staff.update');
        Route::patch('/{id}', [StaffController::class, 'update'])->name('staff.update');
        Route::post('/{id}', [StaffController::class, 'update'])->name('staff.update');
        Route::post('/{id}/arquivar', [StaffController::class, 'archive'])->name('staff.archive');
    });

});

