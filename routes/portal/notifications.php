<?php

use App\Http\Controllers\Portal\Notifications\NotificationController;
use App\Http\Middleware\RequireLocalDevelopmentProfile;
use Illuminate\Support\Facades\Route;

Route::prefix('api/portal/notifications')->name('portal.notifications.')
    ->middleware(RequireLocalDevelopmentProfile::class.':app.development_portal')
    ->controller(NotificationController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('read-all', 'readAll');
        Route::post('broadcast-auth', 'authorizeChannel');
        Route::post('{notification}/read', 'read')->whereNumber('notification');
        Route::post('{notification}/open', 'open')->whereNumber('notification');
    });
