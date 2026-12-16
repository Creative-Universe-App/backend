<?php

use App\Http\Controllers\Fixtures\Support\LoginSupportController;
use App\Http\Controllers\Fixtures\Support\OperationsController;
use App\Http\Controllers\Fixtures\Support\SupportController;
use App\Http\Middleware\RequireLocalPortalFixture;
use Illuminate\Support\Facades\Route;

Route::prefix('api/support')->middleware(RequireLocalPortalFixture::class)
    ->controller(SupportController::class)->group(function () {
        Route::get('guides', 'guides');
        Route::get('tickets', 'index');
        Route::post('tickets', 'store');
        Route::get('queue', 'queue');
        Route::get('tickets/{ticket}', 'show')->whereNumber('ticket');
        Route::post('tickets/{ticket}/claim', 'claim')->whereNumber('ticket');
        Route::patch('tickets/{ticket}/status', 'status')->whereNumber('ticket');
    });

Route::prefix('api/support')->middleware(RequireLocalPortalFixture::class)
    ->controller(LoginSupportController::class)->group(function () {
        Route::post('login-tickets', 'store')->middleware('throttle:10,1');
        Route::get('login-queue', 'queue');
        Route::get('login-queue/{reference}', 'show')->whereUuid('reference');
    });

Route::prefix('api/support/operations')->middleware(RequireLocalPortalFixture::class)
    ->controller(OperationsController::class)->group(function () {
        Route::get('/', 'overview');
        Route::get('audit', 'audit');
    });
