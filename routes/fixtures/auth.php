<?php

use App\Http\Controllers\Fixtures\Auth\DoranLoginController;
use App\Http\Controllers\Fixtures\Auth\OnboardingController;
use App\Http\Controllers\Fixtures\Auth\PortalController;
use App\Http\Controllers\Fixtures\Auth\LocalPortalSessionController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::post('api/auth/doran/login', DoranLoginController::class)
    ->middleware([RequireLocalPortalFixture::class, 'throttle:20,1']);

Route::prefix('api/auth')->middleware(RequireLocalPortalFixture::class)
    ->controller(OnboardingController::class)->group(function () {
        Route::get('onboarding', 'status');
        Route::post('onboarding', 'submit');
        Route::post('onboarding/logout', 'logout');
        Route::post('creative-approvals/{candidate}/decision', 'decision')->whereNumber('candidate');
        Route::post('lifecycle/{candidate}/{action}', 'lifecycle')->whereNumber('candidate')->whereIn('action', ['resign', 'reactivate']);
    });

Route::prefix('api/auth')->middleware(RequireLocalPortalFixture::class)
    ->controller(LocalPortalSessionController::class)->group(function () {
        Route::post('login', 'login')->middleware('throttle:20,1');
        Route::get('me', 'me');
        Route::get('admin', 'admin');
        Route::get('devices', 'index');
        Route::delete('devices/{device}', 'revoke')->whereNumber('device');
        Route::post('logout', 'logout');
        Route::post('logout-all', 'logoutAll');
    });

Route::prefix('api/auth')->middleware(RequireLocalPortalFixture::class)
    ->controller(PortalController::class)->group(function () {
        Route::get('home', 'home');
        Route::get('home/modules/{module}', 'module');
        Route::get('account', 'account');
        Route::patch('account', 'updateAccount');
        Route::get('account/photo', 'photo');
        Route::post('account/photo', 'replacePhoto');
        Route::delete('account/photo', 'removePhoto');
    });
