<?php

use App\Http\Controllers\CalendarController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentsController;
use App\Http\Controllers\HomepageController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProposalsController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Auth::check() ? redirect('homepage') : Inertia::render('Welcome');
});

Route::get('/homepage', HomepageController::class)->middleware(['auth', 'verified'])->name('homepage');

Route::get('/simular', [HomepageController::class, 'simular'])->name('simular');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::group(['prefix' => 'dashboard'], function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/analyse', [DashboardController::class, 'analyse'])->name('dashboard.analyse');
        Route::get('/leads', [DashboardController::class, 'leads'])->name('dashboard.leads');
        Route::get('/contracts', [DashboardController::class, 'contracts'])->name('dashboard.contracts');
    });

    Route::get('/apolices', PolicyController::class)->name('policies');

    Route::get('/documentos', DocumentsController::class)->name('documents');

    Route::get('/calendario', CalendarController::class)->name('calendar');

});

require __DIR__ . '/auth.php';
require __DIR__ . '/proposals.php';
require __DIR__ . '/staff.php';


