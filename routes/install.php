<?php

use App\Http\Controllers\InstallationController;
use Illuminate\Support\Facades\Route;

Route::get('install', [InstallationController::class, 'show'])->name('installation.show');
Route::post('install', [InstallationController::class, 'store'])->name('installation.store');
