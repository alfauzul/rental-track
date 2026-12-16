<?php

use App\Http\Controllers\AccessController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LoginController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'send'])->middleware('throttle:5,1')->name('login.send');
    Route::get('/login/{token}', [LoginController::class, 'confirm'])->name('login.confirm');
    Route::post('/login/{token}', [LoginController::class, 'redeem'])->middleware('throttle:10,1')->name('login.redeem');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

    Route::get('/', [HomeController::class, 'home'])->name('home');
    Route::get('/services', [HomeController::class, 'services'])->name('services');
    Route::get('/profile', [AccessController::class, 'profile'])->name('profile');

    // Phase 2 to 4 screens; Glide stays in use for these until they are built.
    Route::get('/rental', fn () => app(HomeController::class)->soon('Rental'))->name('rental');
    Route::get('/mob', fn () => app(HomeController::class)->soon('MOB'))->name('mob');
    Route::get('/demob', fn () => app(HomeController::class)->soon('DEMOB'))->name('demob');
    Route::get('/service', fn () => app(HomeController::class)->soon('Service'))->name('service');
    Route::get('/soon', fn () => app(HomeController::class)->soon())->name('soon');

    Route::middleware('can:admin')->group(function () {
        Route::get('/team', [AccessController::class, 'team'])->name('team');
        Route::get('/team/{staff}', [AccessController::class, 'member'])->name('team.show');
        Route::post('/team/{staff}/access', [AccessController::class, 'save'])->name('team.access');
    });
});
