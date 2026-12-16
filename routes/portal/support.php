<?php

use App\Http\Controllers\Portal\Support\LoginSupportController;
use App\Http\Controllers\Portal\Support\SupportController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/support')->name('portal.support.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(LoginSupportController::class)->group(function () {
        Route::post('login-tickets', 'store')->middleware('throttle:10,1,portal-login-support');
        Route::get('login-queue', 'queue')->name('login-queue');
        Route::get('login-queue/{reference}', 'show')->whereUuid('reference')->name('login-detail');
        Route::post('login-queue/{reference}/{action}', 'update')->whereUuid('reference')
            ->whereIn('action', ['assign', 'reopen', 'status', 'follow-up', 'request-handoff']);
    });

Route::prefix('api/portal/support/tickets')->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(SupportController::class)->group(function () {
        Route::post('/', 'store');
        Route::get('/', 'index');
        Route::get('queue', 'queue');
        Route::get('summary', 'summary');
        Route::get('{ticket}', 'show')->whereNumber('ticket');
        Route::get('{ticket}/attachment', 'attachment')->whereNumber('ticket');
        Route::post('{ticket}/claim', 'claim')->whereNumber('ticket');
        Route::patch('{ticket}/status', 'status')->whereNumber('ticket');
        Route::post('{ticket}/assignment', 'assign')->whereNumber('ticket');
        Route::post('{ticket}/handoff-request', 'requestHandoff')->whereNumber('ticket');
    });

Route::get('api/portal/support/guides', [SupportController::class, 'guides'])
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal');
